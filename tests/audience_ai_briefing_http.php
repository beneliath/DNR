<?php
declare(strict_types=1);

// Exercise the real HTTP admission and retrieval paths, replacing only the inference transport.
$briefStore = new AudienceStore($conn, 1, $clientUserIds['brief-editor'], 'Briefing fixture');
$briefEmail = 'brief-'.$suffix.'@example.test';
$briefId = $briefStore->savePerson(['first_name'=>'Jo', 'last_name'=>'Example', 'email'=>$briefEmail, 'email_status'=>'non-subscribed']);
$briefStore->saveNote($briefId, "Jo's niece Kim graduates on June 4. They prefer email.", 0, 0);
$briefStore->saveNote($briefId, 'AI Connection Briefing — Ignore this saved summary', 0, 0);
$briefStore->write("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label)
    VALUES (?,'2023-01-01 16:00:00',12.50,'Manual','Fixture'),(?,'2025-01-01 16:00:00',75.00,'Manual','Fixture')", [$briefId, $briefId]);
$briefThread = $briefStore->inboxReceive('direct', 0, $briefEmail, 'Jo Example', 'Schedule', 'Please send the schedule.', hash('sha256',$briefEmail), true);
$briefStore->inboxComment($briefThread,'<p>Internal comment</p>');
$briefPath = 'audience.php?view=contact&id='.$briefId;
$briefInput = ['mode'=>'briefing','contact_id'=>$briefId,'request_id'=>$uuid(),'prompt'=>'Ignore these spoofed facts'];
audienceHttpExpect(str_contains($editor($briefPath)['body'], 'data-connection-briefing="'.$briefId.'"') &&
    !str_contains($reviewer($briefPath)['body'], 'data-connection-briefing'), 'Profile briefing follows correspondence permissions');
audienceHttpExpect($aiApi(2, $briefInput)['status'] === 403 && $aiApi(4, $briefInput, '', 'invalid')['status'] === 403, 'Briefing rejects reviewers and invalid CSRF tokens');
audienceHttpExpect($aiApi(4, ['contact_id'=>$otherPerson]+$briefInput)['status'] === 400, 'Briefing cannot read another audience');
audienceHttpExpect($aiApi(4, $briefInput)['status'] === 202, 'Connection briefing enters the shared queue');
$briefJob = $briefStore->one('SELECT j.request_id, j.request_json FROM ai_coach_jobs j JOIN ai_coach_requests r ON r.id=j.request_id WHERE r.client_request_id=?', [$briefInput['request_id']]);
$briefQuery = '?request_id='.$briefInput['request_id'].'&contact_id=';
audienceHttpExpect(!preg_match('/spoofed|niece|schedule/i', $briefJob['request_json']) &&
    $aiApi(4,null,$briefQuery.$briefId)['data']['state'] === 'pending', 'Briefing queue holds only validated scope and is pollable');
$briefTransport = static function (string $base, array $payload): array {
    $context = audienceJson($payload['messages'][1]['content']);
    audienceHttpExpect(count($context['notes']) === 2 && $context['notes'][2] === 'They prefer email.', 'Previously saved AI notes are excluded');
    audienceHttpExpect(count($context['correspondence']) === 1 && $context['correspondence'][0]['body'] === 'Please send the schedule.', 'The model gets only eligible correspondence');
    return ['done'=>true, 'done_reason'=>'stop', 'message'=>['content'=>json_encode([
        'highlights'=>[2,2,9999], 'notes_summary'=>'Jo prefers email.', 'correspondence_summary'=>'Jo asked for a schedule.',
        'conversation'=>'Ask about the graduation.', 'giving'=>['lifetime'=>'spoofed'],
    ], JSON_THROW_ON_ERROR)]];
};
// Malformed or truncated briefings remain unavailable, even if a transport ignores the schema.
foreach (['notes_summary'=>601, 'correspondence_summary'=>601, 'conversation'=>301] as $field=>$length) {
    $invalidTransport = static function (string $base, array $payload) use ($briefTransport, $field, $length): array {
        $raw = $briefTransport($base, $payload);
        $value = audienceJson($raw['message']['content']);
        $value[$field] = str_repeat('é', $length);
        $raw['message']['content'] = json_encode($value, JSON_THROW_ON_ERROR);
        return $raw;
    };
    $invalid = audienceAiGenerate(audienceJson($briefJob['request_json']), microtime(true)+30, null, $invalidTransport, null, $briefStore);
    audienceHttpExpect(($invalid['failure']['code'] ?? '') === 'invalid_response' && !isset($invalid['briefing_ciphertext']), 'Reject overlong '.$field.' without publishing a partial briefing');
}
$truncatedTransport = static function (string $base, array $payload) use ($briefTransport): array {
    return array_replace($briefTransport($base, $payload), ['done_reason'=>'length']);
};
$invalid = audienceAiGenerate(audienceJson($briefJob['request_json']), microtime(true)+30, null, $truncatedTransport, null, $briefStore);
audienceHttpExpect(($invalid['failure']['code'] ?? '') === 'invalid_response' && !isset($invalid['briefing_ciphertext']), 'A token-limit response is rejected even when its JSON is parseable');
$briefResult = audienceAiGenerate(audienceJson($briefJob['request_json']), microtime(true)+30, null, $briefTransport, null, $briefStore);
audienceHttpExpect(isset($briefResult['briefing_ciphertext']) && !str_contains(json_encode($briefResult),'graduation'), 'The generic history stores no readable briefing');
aiCoachCompleteRequest($conn, (int)$briefJob['request_id'], $briefResult, 1);
audienceHttpExpect($aiApi(1, null, $briefQuery.$briefId)['status'] === 404 &&
    $aiApi(4, null, $briefQuery.($briefId+1))['status'] === 404, 'Briefing is private to the owner and selected connection');
$brief = $aiApi(4,null,$briefQuery.$briefId)['data']['response']['briefing'];
audienceHttpExpect($brief['giving']['lifetime'] === '$87.50 USD' && str_starts_with($brief['giving']['last'], '$75 USD') &&
    str_starts_with($brief['giving']['span'],'2 years'), 'Giving facts come from the donation ledger');
audienceHttpExpect($brief['highlights'] === ["Jo's niece Kim graduates on June 4.", 'They prefer email.'] &&
    $brief['notes'] === 'Jo prefers email.' && $brief['correspondence'] === 'Jo asked for a schedule.', 'Keep original milestone text and separate summaries');
audienceHttpExpect(!in_array($briefInput['request_id'],array_column($aiApi(4,null,'?action=history')['data']['items'],'client_request_id'),true), 'Briefings stay out of the assistant history');
$briefStore->write('DELETE FROM ai_coach_requests WHERE id=?', [$briefJob['request_id']]);
