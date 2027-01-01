<?php

namespace App\Notifications\Reviews;

use App\Models\Review;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Mail to a review's starter. The seat names are written by people, so they
 * are quoted as data. The re-review prompt carries each seat's code, the same
 * code the invite shows the starter.
 */
class ReviewAttention extends Notification
{
    /**
     * @param  'stale'|'all_in'  $kind
     * @param  list<array{label: string, code: string}>  $seats
     */
    public function __construct(
        public Review $review,
        public string $kind,
        public int $version,
        public array $seats,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->kind === 'all_in' ? 'Artfct review: all verdicts are in' : 'Artfct review: verdicts are stale')
            ->line($this->review->question);

        if ($this->kind === 'all_in') {
            $mail->line("Every seat has a verdict on v{$this->version}. Open the review to read them and decide.");
        } else {
            $mail->line("The page is now v{$this->version}, so these verdicts are on an older version. Ask each agent to read v{$this->version} and submit again.");

            foreach ($this->seats as $seat) {
                $mail->line("Seat \"{$seat['label']}\". Paste this into that agent:");
                $mail->line($this->rereviewPrompt($seat['code']));
            }
        }

        return $mail->action('Open the review', route('artifacts.review', ['artifactId' => $this->review->artifact_id]));
    }

    private function rereviewPrompt(string $code): string
    {
        return "Artfct review {$this->review->public_id}, seat {$code}: the page is now v{$this->version}. Read it, then call review_submit with review_id {$this->review->public_id}, seat {$code}, version {$this->version}, your verdict, and a new idempotency_key.";
    }
}
