<?php

namespace Hanzalah\StripeEventGuard\Console;

use Hanzalah\StripeEventGuard\Ledger;
use Illuminate\Console\Command;

class PruneCommand extends Command
{
    protected $signature = 'stripe-guard:prune {--days=90 : Delete handled events older than this}';

    protected $description = 'Delete old handled Stripe events from the ledger. Failed events are kept';

    public function handle(Ledger $ledger): int
    {
        $days = max(31, (int) $this->option('days'));
        $deleted = $ledger->prune($days);
        $this->line("Deleted {$deleted} handled events older than {$days} days.");

        return self::SUCCESS;
    }
}
