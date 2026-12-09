<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Budget alert ("alert": a project or phase just went over budget or at
 * risk) or the Monday summary ("digest").
 */
class BudgetAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function __construct(
        public string $type,
        public array $rows,
        public string $recipientName = '',
        public bool $whiteLabel = false,
    ) {
    }

    public function envelope(): Envelope
    {
        $prefix = $this->whiteLabel ? '' : 'Modulia - ';

        if ($this->type === 'digest') {
            return new Envelope(subject: $prefix . 'Rezumat saptamanal costuri: ' . count($this->rows) . ' ' . (count($this->rows) === 1 ? 'proiect cere' : 'proiecte cer') . ' atentie');
        }

        $first = $this->rows[0];
        $subject = count($this->rows) === 1
            ? ($first['status'] === 'over_budget' ? 'Peste buget: ' : 'Risc buget: ') . $first['project_name'] . ($first['phase_name'] ? ' / ' . $first['phase_name'] : '')
            : 'Alerte buget: ' . count($this->rows) . ' situatii noi';

        return new Envelope(subject: $prefix . $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.budget-alerts',
            with: [
                'type' => $this->type,
                'rows' => $this->rows,
                'recipientName' => $this->recipientName,
                'whiteLabel' => $this->whiteLabel,
            ],
        );
    }
}
