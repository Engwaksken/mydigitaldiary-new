<?php

namespace App\Console\Commands;

use App\Services\CampaignSender;
use Illuminate\Console\Command;

class SendEmailCampaigns extends Command
{
    protected $signature = 'campaigns:send';

    protected $description = 'Send the next batch of approved email campaigns, within the configured limits.';

    public function handle(CampaignSender $sender): int
    {
        $this->info($sender->run().' campaign email(s) sent.');

        return self::SUCCESS;
    }
}
