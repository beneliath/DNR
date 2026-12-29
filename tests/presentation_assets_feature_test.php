<?php

declare(strict_types=1);
require_once __DIR__ . '/support/source_modules.php';


require_once __DIR__ . '/../src/presentation_helpers.php';

function expectPresentationAssetFeature(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Presentation asset feature test failed: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$migration = file_get_contents($root . '/migrations/20260825_add_presentation_assets.sql');
$manifest = file_get_contents($root . '/migrations/order.txt');
$asset_helper = file_get_contents($root . '/src/presentation_asset_helpers.php');
$asset_route = file_get_contents($root . '/src/presentation_asset.php');
$presentation_helper = file_get_contents($root . '/src/presentation_helpers.php');
$template = file_get_contents($root . '/src/templates/presentation_form.php');
$new_engagement = file_get_contents($root . '/src/index.php');
$edit_engagement = file_get_contents($root . '/src/edit_engagement.php');
$engagement_write = file_get_contents($root . '/src/app/Service/EngagementWrite.php');
$view_engagement = file_get_contents($root . '/src/view_engagement.php');
$presentation_script = file_get_contents($root . '/src/assets/js/presentation-form.js');
$page_actions = readModuleSource($root . '/src/assets/js/page-actions.js');
$modern_css = file_get_contents($root . '/src/assets/css/modern.css');
$button_css = file_get_contents($root . '/src/assets/css/buttons.css');
$view_engagement_css = file_get_contents($root . '/src/assets/css/pages/view_engagement.css');
$production_ini = file_get_contents($root . '/docker/php-production.ini');
$development_ini = file_get_contents($root . '/docker/php-development.ini');
$compose = file_get_contents($root . '/docker-compose.yaml');

expectPresentationAssetFeature(
    str_contains($migration, 'slide_deck_pdf LONGBLOB')
        && str_contains($migration, 'speaker_notes_qr_image MEDIUMBLOB')
        && str_contains($migration, 'speaker_website_qr_image MEDIUMBLOB')
        && str_contains($migration, 'speaker_donation_qr_image MEDIUMBLOB')
        && str_contains($manifest, '20260825_add_presentation_assets.sql'),
    'the ordered migration should store the PDF and each QR image on presentations.'
);

expectPresentationAssetFeature(
    array_keys(array_filter(presentationAssetDefinitions(), static fn(array $asset): bool => $asset['kind'] === 'pdf')) === ['speaker_notes']
        && presentationAssetDefinitionForQueryType('slides') === presentationAssetDefinitionForQueryType('notes'),
    'Speaker Notes is the only PDF asset; legacy URLs resolve to the same definition.'
);

expectPresentationAssetFeature(
    str_contains($new_engagement, 'enctype="multipart/form-data"')
        && str_contains($edit_engagement, 'enctype="multipart/form-data"')
        && str_contains($new_engagement, 'attachPresentationAssetChanges')
        && str_contains($engagement_write, 'attachPresentationAssetChanges'),
    'new and edit engagement submissions should accept and validate presentation uploads.'
);

expectPresentationAssetFeature(
    str_contains($template, 'presentation_pdf_upload.php')
        && str_contains($template, 'presentation_short_links.php') && !str_contains($template, 'data-paste-qr'),
    'the form accepts notes PDFs and uses generated QR codes.'
);

foreach (['speaker_notes' => 'notes'] as $pdf_type => $query_type) {
    $render_pdf_upload = static function (string $presentation_pdf_type): string {
        $presentation_dom_id = 7;
        $is_saved_presentation = true;
        $presentation = [
            'id' => 123,
            'has_speaker_notes' => true, 'speaker_notes_filename' => 'notes.pdf', 'speaker_notes_size' => 2097152,
        ];
        ob_start();
        include __DIR__ . '/../src/templates/presentation_pdf_upload.php';
        return (string) ob_get_clean();
    };
    $pdf_markup = $render_pdf_upload($pdf_type);
    $document = Dom\HTMLDocument::createFromString('<!doctype html>' . $pdf_markup, Dom\HTML_NO_DEFAULT_NS);
    $xpath = new Dom\XPath($document);
    expectPresentationAssetFeature(
        $xpath->query('//input[@type="file" and @name="presentations[7][' . $pdf_type . ']"]')->length === 1
            && $xpath->query('//input[@type="file"]')->length === 1
            && $xpath->query('//input[@type="checkbox" and @name="presentations[7][remove_' . $pdf_type . ']"]')->length === 1
            && $xpath->query('//a[@href="presentation_asset.php?id=123&type=' . $query_type . '" and @target="_blank"]')->length === 1
            && str_contains($pdf_markup, $query_type . '.pdf')
            && str_contains($pdf_markup, 'PDF Speaker Notes')
            && str_contains($pdf_markup, '2.0 MB'),
        'the ' . $pdf_type . ' pane must bind its upload, removal, view link, and metadata to the same asset.'
    );
}

expectPresentationAssetFeature(
    str_contains($asset_route, 'startSecureSession();')
        && str_contains($asset_route, 'requireLogin();')
        && str_contains($asset_route, 'sendPresentationPdfViewHeaders($filename)')
        && str_contains($asset_helper, "'Content-Disposition: inline;")
        && str_contains($asset_helper, "Content-Type: application/pdf")
        && str_contains($asset_route, "'X-Content-Type-Options: nosniff'")
        && str_contains($asset_route, 'presentationAssetDefinitionForQueryType'),
    'the asset route should be authenticated and allowlisted, with PDFs displayed in the browser.'
);

expectPresentationAssetFeature(
    str_contains($view_engagement, 'View PDF Speaker Notes')
        && str_contains($view_engagement, 'presentation_short_links.php'),
    'engagement details show Speaker Notes and generated links.'
);

expectPresentationAssetFeature(
    preg_match('/\.presentation-view-pdf:hover,\s*\.presentation-view-pdf:focus-visible\s*\{[^}]*background:\s*var\(--control-hover-bg\);[^}]*color:\s*var\(--control-hover-fg\);[^}]*text-decoration:\s*none;[^}]*transform:\s*translateY\(-1px\);/s', $view_engagement_css) === 1
        && !preg_match('/\.presentation-view-pdf:hover,[^{]*\{[^}]*text-decoration:\s*underline;/s', $view_engagement_css),
    'the PDF Speaker Notes link should use the standard colored hover treatment without an underline.'
);

expectPresentationAssetFeature(
    str_contains($presentation_script, 'navigator.clipboard.read()')
        && str_contains($presentation_script, 'navigator.permissions.query({ name: "clipboard-read" })')
        && str_contains($presentation_script, 'event.clipboardData')
        && substr_count($presentation_script, 'document.addEventListener("paste",') === 1
        && str_contains($presentation_script, 'document.addEventListener("paste", pasteQrImage)')
        && !str_contains($presentation_script, 'data-qr-paste-zone')
        && str_contains($presentation_script, 'new DataTransfer()')
        && str_contains($presentation_script, 'URL.createObjectURL(input.files[0])')
        && str_contains($presentation_script, 'URL.revokeObjectURL(previewUrl)')
        && str_contains($presentation_script, 'if (!shouldReleaseQrPreviews(event)) return;')
        && !str_contains($presentation_script, 'readAsDataURL')
        && str_contains($page_actions, "new ClipboardItem({ 'image/png': png })")
        && str_contains($page_actions, "activeQrCopyStatus.textContent = ''")
        && str_contains($page_actions, 'activeQrCopyButton.classList.remove')
        && str_contains($page_actions, 'if (requestId !== latestRequestId) return;')
        && str_contains($page_actions, "document.getElementById('qr-code-preview')")
        && str_contains($page_actions, 'preview.showModal()')
        && !str_contains($page_actions, 'window.open('),
    'QR images should support paste input, single-active clipboard feedback, and a themed in-app fallback preview.'
);

expectPresentationAssetFeature(
    str_contains($modern_css, 'html body button.presentation-qr-preview img')
        && str_contains($modern_css, 'width: 160px !important;')
        && str_contains($modern_css, 'height: 160px !important;')
        && str_contains($modern_css, 'align-self: center;')
        && str_contains($button_css, '.presentation-paste-button')
        && str_contains($button_css, 'background: var(--btn-hover) !important;')
        && str_contains($modern_css, 'overflow-wrap: anywhere;')
        && !str_contains($modern_css, '.presentation-paste-zone'),
    'QR previews should reserve centered layout space and paste buttons should use the project hover treatment.'
);

expectPresentationAssetFeature(
    str_contains($asset_helper, 'PRESENTATION_SPEAKER_NOTES_MAX_BYTES = 100 * 1024 * 1024')
        && str_contains($asset_helper, 'PDF Speaker Notes must be 100 MB or smaller.')
        && str_contains($template, 'PDF Speaker Notes may be up to 100 MB.')
        && str_contains($presentation_script, 'PDF Speaker Notes may be up to 100 MB.')
        && str_contains($asset_helper, "!== 'application/pdf'")
        && str_contains($asset_helper, "preg_match('/\\A%PDF-")
        && str_contains($asset_helper, 'startxref\\s+\\d+\\s+%%EOF')
        && str_contains($production_ini, 'memory_limit=512M')
        && str_contains($production_ini, 'post_max_size=600M')
        && str_contains($production_ini, 'upload_max_filesize=500M')
        && str_contains($development_ini, 'post_max_size=600M')
        && str_contains($development_ini, 'upload_max_filesize=500M')
        && str_contains($compose, '/tmp:rw,noexec,nosuid,size=2560m')
        && str_contains($compose, 'DNR_DATABASE_BACKUP_MAX_BYTES:-0')
        && str_contains($compose, '--max-allowed-packet=128M'),
    'PDF validation, request handling, temporary storage, and database transport should accommodate the documented 100 MB limit.'
);

$pdf_path = tempnam(sys_get_temp_dir(), 'dnr-presentation-pdf-');
if ($pdf_path === false) {
    throw new RuntimeException('Unable to create a temporary PDF fixture.');
}
file_put_contents(
    $pdf_path,
    "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\nxref\n0 2\n"
        . "0000000000 65535 f \n0000000009 00000 n \ntrailer\n<< /Root 1 0 R /Size 2 >>\n"
        . "startxref\n52\n%%EOF\n"
);
try {
    $pdf = presentationSpeakerNotesFromPath($pdf_path, '../../Unsafe Deck.PDF', false);
    expectPresentationAssetFeature(
        $pdf['mime_type'] === 'application/pdf'
            && $pdf['filename'] === 'Unsafe Deck.PDF'
            && $pdf['size'] > 0
            && strlen($pdf['sha256']) === 32,
        'a valid PDF should be normalized with a safe basename and integrity hash.'
    );
} finally {
    unlink($pdf_path);
}

$invalid_path = tempnam(sys_get_temp_dir(), 'dnr-presentation-invalid-');
if ($invalid_path === false) {
    throw new RuntimeException('Unable to create a temporary invalid upload fixture.');
}
file_put_contents($invalid_path, '<html>not a pdf</html>');
try {
    presentationSpeakerNotesFromPath($invalid_path, 'not-a-pdf.pdf', false);
    expectPresentationAssetFeature(false, 'a non-PDF upload should be rejected.');
} catch (InvalidArgumentException $exception) {
    expectPresentationAssetFeature(
        str_contains($exception->getMessage(), 'valid PDF'),
        'an invalid PDF should return a useful validation message.'
    );
} finally {
    unlink($invalid_path);
}

$truncated_pdf_path = tempnam(sys_get_temp_dir(), 'dnr-presentation-truncated-pdf-');
if ($truncated_pdf_path === false) {
    throw new RuntimeException('Unable to create a truncated PDF fixture.');
}
file_put_contents($truncated_pdf_path, "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n");
try {
    presentationSpeakerNotesFromPath($truncated_pdf_path, 'truncated.pdf', false);
    expectPresentationAssetFeature(false, 'a PDF without a final cross-reference marker should be rejected.');
} catch (InvalidArgumentException $exception) {
    expectPresentationAssetFeature(
        str_contains($exception->getMessage(), 'valid PDF'),
        'a truncated PDF should return a useful validation message.'
    );
} finally {
    unlink($truncated_pdf_path);
}

$upload_only_presentations = normalizeEngagementPresentations(
    [7 => ['topic_title' => '', 'speaker_id' => 1]],
    '2026-08-20',
    '2026-08-22',
    1,
    false,
    ['7' => true]
);
expectPresentationAssetFeature(
    count($upload_only_presentations) === 1
        && $upload_only_presentations[0]['_form_key'] === '7'
        && $upload_only_presentations[0]['topic_title'] === ''
        && $upload_only_presentations[0]['presentation_date'] === null
        && $upload_only_presentations[0]['presentation_time'] === null,
    'an upload-only presentation should be retained so details can be filled in later.'
);

expectPresentationAssetFeature(
    str_contains($presentation_helper, 'applyPresentationAssetChanges')
        && str_contains($presentation_helper, "'asset_changes'")
        && str_contains($edit_engagement, 'mergeStoredPresentationAssetMetadata'),
    'asset replacements and removals should participate in transactional presentation synchronization.'
);

expectPresentationAssetFeature(
    presentationAssetByteRange('', 100) === null
        && presentationAssetByteRange('bytes=10-19', 100) === [
            'start' => 10, 'end' => 19, 'length' => 10,
        ]
        && presentationAssetByteRange('bytes=95-', 100) === [
            'start' => 95, 'end' => 99, 'length' => 5,
        ]
        && presentationAssetByteRange('bytes=-8', 100) === [
            'start' => 92, 'end' => 99, 'length' => 8,
        ],
    'asset delivery should parse bounded, open-ended, and suffix byte ranges.'
);
try {
    presentationAssetByteRange('bytes=100-101', 100);
    expectPresentationAssetFeature(false, 'an out-of-bounds byte range should be rejected.');
} catch (OutOfRangeException $exception) {
    expectPresentationAssetFeature(true, 'an out-of-bounds byte range should return 416.');
}
expectPresentationAssetFeature(
    str_contains($asset_route, 'asset_size')
        && str_contains($asset_route, 'HTTP_IF_NONE_MATCH')
        && str_contains($asset_route, 'HTTP_IF_RANGE')
        && str_contains($asset_route, 'hash_equals($etag, $if_range)')
        && strpos($asset_route, 'HTTP_IF_NONE_MATCH') < strpos($asset_route, '$data_stmt')
        && str_contains($asset_route, "' = UNHEX(?) AND '")
        && str_contains($asset_route, 'Content-Range: bytes '),
    'asset delivery should validate stable metadata and 304 responses before reading BLOB bytes, with range support.'
);

// Upload references belong to the current submission, whether the source file was staged or uploaded normally.
$rows = [['_form_key'=>'2', 'id'=>null], ['_form_key'=>'5', 'id'=>null]];
$upload = ['filename'=>'session.pdf', 'size'=>30, 'path'=>'/example/staged'];
$form = [2=>[], 5=>['upload_from'=>['speaker_notes'=>'2']]];
$staged = [2=>['speaker_notes'=>$upload]];
$changes = attachPresentationAssetChanges($rows, $form, [], $staged);
expectPresentationAssetFeature($changes[1]['asset_changes']['speaker_notes'] === ['action'=>'replace', 'asset'=>$upload],
    'the copy receives the same validated file from a single upload');
foreach ([['ppt_slidedeck'=>'2'], ['speaker_notes'=>'99'], ['speaker_notes'=>['2']]] as $invalidSource) {
    try {
        attachPresentationAssetChanges($rows, [5=>['upload_from'=>$invalidSource]], [], $staged);
        throw new RuntimeException('Unmatched duplicate file reference accepted');
    } catch (InvalidArgumentException) {}
}

echo "Presentation asset feature tests passed.\n";
