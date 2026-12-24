<?php
// Run against the disposable audience with authenticated clients and the real bulk worker.
(static function () use ($conn, $editor, $reviewer): void {
    $store = new AudienceStore($conn, 1, 0, 'Bulk tag fixture');
    $suffix = bin2hex(random_bytes(5));
    $path = 'audience.php?view=contacts';
    $tagName = 'Year-end donors '.$suffix;
    $old = $store->saveTag('Existing '.$suffix, 0, 0);
    $archived = $store->saveTag('Archived '.$suffix, 0, 0);
    $store->setDefinitionArchived('tag', $archived, 1, true);
    $emails = ["tag-one-$suffix@example.test", "tag-two-$suffix@example.test"];
    $ids = [];
    foreach ($emails as $email) {
        $ids[] = $store->savePerson(['email'=>$email, 'first_name'=>"Tag fixture $suffix", 'tag_ids'=>[$old], 'email_status'=>'non-subscribed']);
    }
    $post = ['action'=>'bulk', 'operation'=>'tag', 'selection_scope'=>'selected', 'selected'=>[$ids[0]],
        'csrf_token'=>audienceHttpCsrf($editor($path)), 'new_tag_name'=>"  $tagName  "];
    $counts = static fn() => $store->one('SELECT (SELECT COUNT(*) FROM marketing_tags) tags, (SELECT COUNT(*) FROM marketing_jobs) jobs');
    $before = $counts();
    $denied = $reviewer($path, array_replace($post, ['csrf_token'=>audienceHttpCsrf($reviewer($path))]));
    audienceHttpExpect($denied['status'] === 403, 'Reviewers cannot create a tag in a bulk action');
    foreach ([['new_tag_name'=>'   '], ['new_tag_name'=>str_repeat('x',101)], ['new_tag_name'=>"Archived $suffix"],
              ['tag_id'=>$old], ['operation'=>'untag'], ['selection_scope'=>'all', 'q'=>"not-found-$suffix"]] as $invalid) {
        $response = $editor($path, array_replace($post, $invalid));
        audienceHttpExpect($response['status'] === 200 && str_contains($response['body'], 'audience-notice error'),
            'Invalid tag requests and empty selections are rejected');
    }
    audienceHttpExpect($counts() === $before, 'Rejected actions leave no new tag or queued job');
    $run = static function (array $data, int $total) use ($editor, $path, $store, $conn): int {
        $response = $editor($path, $data);
        preg_match('/id=(\d+)/', $response['headers'], $match);
        audienceHttpExpect($response['status'] === 302 && isset($match[1]), 'Bulk tagging queues a job');
        $job = $store->job((int)$match[1]);
        audienceHttpExpect((int)$job['total'] === $total && !isset($job['params']['new_tag_name']), 'Only the resolved tag ID and scoped selection reach the worker');
        $worker = new AudienceStore($conn, 1, (int)$job['actor_user_id'], $job['actor_label']);
        $worker->processJob((int)$match[1]);
        return (int)$job['params']['tag_id'];
    };
    $new = $run($post, 1);
    $has = static fn(int $id, int $tag) => in_array($tag, $store->person($id)['tag_ids']);
    audienceHttpExpect($has($ids[0], $new) && $has($ids[0], $old) && !$has($ids[1], $new), 'Adding a new tag preserves other tags and skips unselected connections');
    audienceHttpExpect($store->one('SELECT name FROM marketing_tags WHERE id=?', [$new])['name'] === $tagName, 'The new name is trimmed');
    $again = $run(array_replace($post, ['selection_scope'=>'all', 'q'=>"Tag fixture $suffix", 'new_tag_name'=>strtoupper($tagName)]), 2);
    audienceHttpExpect($again === $new && $has($ids[1], $new), 'All matching connections use the existing tag even when case differs');
    $paste = ['csrf_token'=>$post['csrf_token'], 'action'=>'bulk_tag_paste', 'operation'=>'tag', 'new_tag_name'=>"Pasted $suffix", 'emails'=>$emails[1]];
    $pasted = $run($paste, 1);
    audienceHttpExpect($has($ids[1], $pasted) && !$has($ids[0], $pasted), 'Pasted addresses can get a new tag');
    unset($paste['new_tag_name']);
    $run(array_replace($paste, ['operation'=>'untag', 'tag_id'=>$pasted]), 1);
    audienceHttpExpect(!$has($ids[1], $pasted) && $has($ids[1], $new) && $has($ids[1], $old), 'Removing an existing tag leaves other tags intact');
})();
