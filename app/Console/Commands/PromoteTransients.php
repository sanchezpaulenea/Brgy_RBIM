<?php

namespace App\Console\Commands;

use App\Services\ResidentManagement\Migration\TransientPromotionService;
use Illuminate\Console\Command;

class PromoteTransients extends Command
{
    protected $signature = 'rbim:promote-transients';

    protected $description = 'Re-classify transients who have stayed 6 months as migrants.';

    public function handle(TransientPromotionService $promotion): int
    {
        $count = $promotion->promoteDue();

        $this->components->info($count === 1 ? '1 transient promoted to migrant.' : "{$count} transients promoted to migrant.");

        return self::SUCCESS;
    }
}
