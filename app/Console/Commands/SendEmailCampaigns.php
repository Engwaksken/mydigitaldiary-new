<?php

namespace App\Console\Commands;

use App\Services\CampaignSender;
use App\Services\TesterJoiningSteps;
use Illuminate\Console\Command;
use Throwable;

class SendEmailCampaigns extends Command
{
    protected $signature = 'campaigns:send';

    protected $description = 'Send the next batch of approved email campaigns, within the configured limits.';

    public function handle(CampaignSender $sender, TesterJoiningSteps $steps): int
    {
        try {
            $steps->queue();
        } catch (Throwable $e) {
            report($e); // approved campaigns still go out
        }

        $this->info($sender->run().' campaign email(s) sent.');

        return self::SUCCESS;
    }
}
