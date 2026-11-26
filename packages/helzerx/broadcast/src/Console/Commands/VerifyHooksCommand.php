<?php

namespace HelzerX\Broadcast\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class VerifyHooksCommand extends Command
{
    protected $signature = 'helzerx:verify-hooks';

    protected $description = 'Verify that Pterodactyl core anchor hooks for HelzerX Broadcast remain intact after panel upgrades';

    public function handle(): int
    {
        $adminLayout = resource_path('views/layouts/admin.blade.php');
        if (! File::exists($adminLayout)) {
            $this->error("Could not find {$adminLayout}");
            return self::FAILURE;
        }

        $contents = File::get($adminLayout);
        if (! str_contains($contents, 'admin.helzerx.broadcast.index')) {
            $this->warn('HelzerX Broadcast sidebar hook is missing from resources/views/layouts/admin.blade.php.');
            $this->line('Apply patch: git apply packages/helzerx/broadcast/patches/admin-sidebar.patch');
            return self::FAILURE;
        }

        $this->info('All HelzerX Broadcast Pterodactyl integration hooks are intact.');
        return self::SUCCESS;
    }
}
