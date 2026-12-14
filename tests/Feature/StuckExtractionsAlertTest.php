<?php

use TamirRental\DocumentExtraction\Mail\StuckExtractionsAlert;
use TamirRental\DocumentExtraction\Models\DocumentExtraction;

it('builds with correct subject including extraction count', function () {
    $extractions = collect([
        ['id' => 1, 'status' => 'stuck'],
        ['id' => 2, 'status' => 'stuck'],
        ['id' => 3, 'status' => 'stuck'],
    ]);

    $mailable = new StuckExtractionsAlert($extractions);
    $envelope = $mailable->envelope();

    expect($envelope->subject)->toBe('Alert: 3 Document Extraction(s) Still Stuck');
});

it('uses the correct view', function () {
    $extractions = collect([['id' => 1]]);

    $mailable = new StuckExtractionsAlert($extractions);
    $content = $mailable->content();

    expect($content->view)->toBe('document-extraction::emails.stuck-extractions');
});

it('has no attachments', function () {
    $extractions = collect([['id' => 1]]);

    $mailable = new StuckExtractionsAlert($extractions);

    expect($mailable->attachments())->toBeEmpty();
});

it('exposes the extractions collection', function () {
    $extractions = collect([['id' => 5], ['id' => 10]]);

    $mailable = new StuckExtractionsAlert($extractions);

    expect($mailable->extractions)->toHaveCount(2);
});

it('reports the full total in the subject when only a sample is listed', function () {
    $mailable = new StuckExtractionsAlert(collect([['id' => 1], ['id' => 2]]), total: 4312);

    expect($mailable->envelope()->subject)->toBe('Alert: 4312 Document Extraction(s) Still Stuck')
        ->and($mailable->extractions)->toHaveCount(2);
});

it('renders each extraction with its automatic retry count', function () {
    $extraction = DocumentExtraction::factory()->failed()->make([
        'id' => 563,
        'filename' => 'receipt.jpg',
        'retry_attempts' => 2,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (new StuckExtractionsAlert(collect([$extraction])))
        ->assertSeeInOrderInHtml(['Retries', '563', 'failed', '2', 'receipt.jpg'])
        ->assertSeeInHtml('listed again every 7 days');
});

it('states the configured reminder interval', function () {
    (new StuckExtractionsAlert(collect(), reminderIntervalDays: 3))
        ->assertSeeInHtml('listed again every 3 days');
});
