<?php
declare(strict_types=1);
require_once __DIR__.'/../src/audience_import.php';
$checks = 0;
$expect = static function(bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$headers = ['Transaction date','Transaction timestamp','Transfer ID','Transfer date','Status','First name','Last name','Email','Gross amount','Fee','Net amount'];
$expected = ['donation_date','donation_time','skip','skip','donation_status','first_name','last_name','email','skip','skip','donation_amount'];
$expect(audienceDefaultImportMapping($headers, []) === $expected, 'Gift exports suggest the selected net-giving mappings');
$variants = array_map(fn($header)=>strtoupper(str_replace(' ', '_', $header)), $headers);
$expect(audienceDefaultImportMapping($variants, []) === $expected, 'Header matching ignores capitalization and separators');
$reversed = array_reverse($headers);
$expect(audienceDefaultImportMapping($reversed, []) === array_reverse($expected), 'Mappings follow headers regardless of column order');
$expect(audienceDefaultImportMapping(['Email','Status','First name'], []) === ['email','skip','first_name'], 'Ordinary connection imports do not infer donation status');
$expect(audienceDefaultImportMapping(['Email','Transaction date','Gross amount','Status'], []) === ['email','skip','skip','skip'], 'Gross amounts are not silently substituted for the chosen net basis');
$expect(audienceDefaultImportMapping(['Net amount','Transaction date','Email'], []) === ['donation_amount','donation_date','email'], 'Separate time and status columns remain optional');
$fields = [['id'=>4,'label'=>'Favorite Color','merge_tag'=>'COLOR'],['id'=>5,'label'=>'Net amount','merge_tag'=>'NET'],['id'=>6,'label'=>'Gross amount','merge_tag'=>'GROSS']];
$expect(audienceDefaultImportMapping(['Favorite Color','COLOR','Favorite Color (COLOR)'], $fields) === ['custom:4','custom:4','custom:4'], 'Existing custom-field label and merge-tag matching is preserved');
$expect(audienceDefaultImportMapping($headers, $fields) === $expected, 'Recognized gift exports prefer donation mappings over matching custom amount fields');
echo "Default import mapping checks passed: $checks\n";
