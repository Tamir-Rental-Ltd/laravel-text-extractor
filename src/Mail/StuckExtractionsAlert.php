<?php

namespace TamirRental\DocumentExtraction\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class StuckExtractionsAlert extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, mixed>  $extractions  A bounded sample of the stuck extractions, at most $total of them.
     * @param  int|null  $total  The full number of stuck extractions, when more exist than are listed.
     * @param  int  $reminderIntervalDays  How often a still-stuck extraction is listed again.
     */
    public function __construct(public Collection $extractions, public ?int $total = null, public int $reminderIntervalDays = 7)
    {
        $this->total ??= $this->extractions->count();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Alert: '.$this->total.' Document Extraction(s) Still Stuck',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'document-extraction::emails.stuck-extractions',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
