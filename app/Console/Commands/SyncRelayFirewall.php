<?php

namespace App\Console\Commands;

use App\Services\RelayFirewallService;
use Illuminate\Console\Command;

class SyncRelayFirewall extends Command
{
    protected $signature = 'relay:sync-firewall';
    protected $description = '同步中转落地的认证公网来源名单';

    public function handle(): int
    {
        RelayFirewallService::refresh();
        return self::SUCCESS;
    }
}
