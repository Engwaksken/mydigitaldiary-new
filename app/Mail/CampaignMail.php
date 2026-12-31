<?php

namespace App\Mail;

use App\Models\EmailCampaign;
use App\Models\EngagementSetting;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\CampaignMessage;
use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;

/**
 * One campaign email to one person. Not queued: CampaignSender sends it
 * directly so it can record whether the mail server accepted it.
 */
class CampaignMail extends Mailable
{
    public function __construct(public EmailCampaign $campaign, public User $user, public bool $isTest = false)
    {
    }

    public function build()
    {
        $settings = EngagementSetting::current();
        $site = SiteSetting::current();
        $color = '#00897B';
        $unsubscribeUrl = CampaignMessage::unsubscribeUrl($this->user);

        $data = [
            'siteName' => $site->site_name ?: 'My Digital Diary',
            'logoUrl' => $site->logoUrl(),
            'primaryColor' => $color,
            'body' => CampaignMessage::html($this->campaign, $this->user, $color),
            'text' => CampaignMessage::text($this->campaign, $this->user),
            'unsubscribeUrl' => $unsubscribeUrl,
        ];

        $this->from((string) config('mail.from.address'), $settings->sender_name ?: ($data['siteName'].' Team'));
        if (filled($settings->support_email)) {
            $this->replyTo($settings->support_email);
        }

        return $this->subject(($this->isTest ? '[Test] ' : '').CampaignMessage::subject($this->campaign, $this->user))
            ->view('emails.campaign', $data)
            ->text('emails.campaign-text', $data)
            ->withSymfonyMessage(function (Email $message) use ($unsubscribeUrl): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', "<{$unsubscribeUrl}>");
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
