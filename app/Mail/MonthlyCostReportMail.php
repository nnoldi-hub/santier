<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MonthlyCostReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public array $report,
        public string $recipientName = '',
        public bool $whiteLabel = false,
        public ?string $accountantExport = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->whiteLabel ? '' : 'Modulia - ') . 'Costurile santierelor in ' . $this->report['month_label']);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.monthly-cost-report',
            with: [
                'report' => $this->report,
                'recipientName' => $this->recipientName,
                'whiteLabel' => $this->whiteLabel,
            ],
        );
    }

    public function attachments(): array
    {
        if ($this->accountantExport === null) {
            return [];
        }

        return [
            Attachment::fromData(fn () => $this->accountantExport, 'costuri-santiere-' . $this->report['month'] . '.xlsx')
                ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ];
    }
}
