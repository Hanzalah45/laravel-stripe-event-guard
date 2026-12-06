<?php

namespace Hanzalah\StripeEventGuard;

use Closure;
use Hanzalah\StripeEventGuard\Events\EventProcessed;
use Hanzalah\StripeEventGuard\Events\EventSkipped;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Records which Stripe events were handled.
 *
 * The claim and the work share one database transaction. If the work fails,
 * the claim rolls back with it, so Stripe's next retry runs the work again.
 * Recording the event id first and doing the work after is the usual bug:
 * a failure leaves the id stored and the retry is skipped as a duplicate.
 */
class Ledger
{
    public function __construct(private readonly ConnectionResolverInterface $db) {}

    /**
     * @param  array<string, mixed>  $event  Decoded Stripe event.
     * @param  Closure(): mixed  $work
     * @param  (Closure(mixed): bool)|null  $failed  Returns true when the work's return value means it failed.
     */
    public function run(array $event, string $source, Closure $work, ?Closure $failed = null): Result
    {
        $id = (string) $event['id'];
        $type = (string) ($event['type'] ?? '');
        $created = (int) ($event['created'] ?? 0);
        $objectId = $this->objectId($event);
        $conn = $this->connection();

        $conn->beginTransaction();

        try {
            $row = $conn->table($this->eventsTable())->where('id', $id)->lockForUpdate()->first();

            if ($row && in_array($row->status, [Result::PROCESSED, 'skipped'], true)) {
                $conn->commit();
                event(new EventSkipped($event, Result::DUPLICATE));

                return new Result(Result::DUPLICATE);
            }

            $now = now();

            if ($row) {
                $conn->table($this->eventsTable())->where('id', $id)->update(['status' => 'processing', 'source' => $source, 'updated_at' => $now]);
            } else {
                try {
                    $conn->table($this->eventsTable())->insert([
                        'id' => $id, 'type' => $type, 'object_id' => $objectId, 'event_created' => $created,
                        'status' => 'processing', 'source' => $source, 'attempts' => 0,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Another request holds this event right now. Let Stripe retry later.
                    $conn->rollBack();

                    return new Result(Result::IN_PROGRESS);
                }
            }

            if ($objectId !== null && $this->isOrdered($type)) {
                $version = $conn->table($this->objectsTable())->where('object_id', $objectId)->lockForUpdate()->first();

                if ($version && (int) $version->last_event_created > $created) {
                    $conn->table($this->eventsTable())->where('id', $id)->update([
                        'status' => 'skipped',
                        'last_error' => 'Older than '.$version->last_event_id.', which was already applied to '.$objectId.'.',
                        'processed_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $conn->commit();
                    event(new EventSkipped($event, Result::STALE));

                    return new Result(Result::STALE);
                }
            }

            $value = $work();

            if ($failed !== null && $failed($value)) {
                throw new HandlerFailed($value, $this->describeFailure($value));
            }

            $conn->table($this->eventsTable())->where('id', $id)->update([
                'status' => Result::PROCESSED,
                'attempts' => (int) ($row?->attempts ?? 0) + 1,
                'last_error' => null,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);

            if ($objectId !== null && $this->isOrdered($type)) {
                $conn->table($this->objectsTable())->updateOrInsert(
                    ['object_id' => $objectId],
                    ['last_event_created' => $created, 'last_event_id' => $id, 'updated_at' => now()],
                );
            }

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollBack();
            $this->recordFailure($event, $source, $objectId, $e);

            if ($e instanceof HandlerFailed) {
                return new Result(Result::FAILED, $e->value);
            }

            throw $e;
        }

        event(new EventProcessed($event, $source));

        return new Result(Result::PROCESSED, $value);
    }

    public function isHandled(string $eventId): bool
    {
        return $this->connection()->table($this->eventsTable())
            ->where('id', $eventId)
            ->whereIn('status', [Result::PROCESSED, 'skipped'])
            ->exists();
    }

    /**
     * @param  array<int, string>  $eventIds
     * @return array<int, string>
     */
    public function handledAmong(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        return $this->connection()->table($this->eventsTable())
            ->whereIn('id', $eventIds)
            ->whereIn('status', [Result::PROCESSED, 'skipped'])
            ->pluck('id')
            ->all();
    }

    public function prune(int $days): int
    {
        return $this->connection()->table($this->eventsTable())
            ->whereIn('status', [Result::PROCESSED, 'skipped'])
            ->where('processed_at', '<', now()->subDays($days))
            ->delete();
    }

    public function isOrdered(string $type): bool
    {
        foreach ((array) config('stripe-event-guard.ordered_events', []) as $pattern) {
            if (Str::is($pattern, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function objectId(array $event): ?string
    {
        $id = $event['data']['object']['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function recordFailure(array $event, string $source, ?string $objectId, Throwable $e): void
    {
        try {
            $conn = $this->connection();
            $table = $conn->table($this->eventsTable());
            $error = Str::limit($e->getMessage(), 2000);

            if ($table->clone()->where('id', $event['id'])->exists()) {
                $table->where('id', $event['id'])->update([
                    'status' => Result::FAILED, 'source' => $source, 'last_error' => $error,
                    'attempts' => $conn->raw('attempts + 1'), 'updated_at' => now(),
                ]);

                return;
            }

            $table->insert([
                'id' => (string) $event['id'], 'type' => (string) ($event['type'] ?? ''), 'object_id' => $objectId,
                'event_created' => (int) ($event['created'] ?? 0), 'status' => Result::FAILED, 'source' => $source,
                'attempts' => 1, 'last_error' => $error, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable) {
            // Never hide the original failure because the failure log could not be written.
        }
    }

    private function describeFailure(mixed $value): string
    {
        if (is_object($value) && property_exists($value, 'exception') && $value->exception instanceof Throwable) {
            return $value->exception->getMessage();
        }

        if (is_object($value) && method_exists($value, 'getStatusCode')) {
            return 'Webhook handler returned HTTP '.$value->getStatusCode().'.';
        }

        return 'Webhook handler reported a failure.';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection(config('stripe-event-guard.connection'));
    }

    private function eventsTable(): string
    {
        return (string) config('stripe-event-guard.events_table', 'stripe_guard_events');
    }

    private function objectsTable(): string
    {
        return (string) config('stripe-event-guard.objects_table', 'stripe_guard_objects');
    }
}
