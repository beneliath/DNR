<?php
declare(strict_types=1);

// Runs only under the disposable Audience HTTP suite with an authenticated owner and a second user.
(static function() use ($conn,$actorId,$suffix,$aiApi,$aiFixture) {
    $store=new AudienceStore($conn,1,$actorId,'Giving analysis test');
    $address=$store->one("SELECT id FROM marketing_fields WHERE audience_id=1 AND field_type='address' ORDER BY position,id LIMIT 1");
    $field=$address['id']??$store->saveField(['label'=>'Address','merge_tag'=>'AIGIFTADDRESS','field_type'=>'address'],0,0);
    $zone=new DateTimeZone('America/Chicago');
    $end=new DateTimeImmutable('first day of this month 00:00',$zone);
    $start=$end->modify('-24 months');
    $source='AI-'.$suffix;
    $window=audienceAiReportWindow(['dataset'=>'audience','source'=>$source]);
    // The full database suite also creates address fields for other fixtures.
    // Give this single-address scenario an unambiguous catalog, then restore
    // the shared database before writing contacts or replaying the HTTP query.
    $conn->begin_transaction();
    try {
        $store->write("UPDATE marketing_fields SET field_type='text' WHERE audience_id=1 AND field_type='address' AND id<>?",[$field]);
        $tools=new AudienceAiQueries($store,$window);
    } finally {
        $conn->rollback();
    }
    $ids=[];
    try {
        foreach (['steady','gap','oregon','archived','deleted','none'] as $kind) {
            $id=$ids[$kind]=$store->savePerson(['email'=>"gift-$kind-$suffix@example.invalid",'email_status'=>'non-subscribed']);
            $location=match ($kind) {
                'oregon'=>"123 Test St\n\nSalem\nOR\n97301\nUS",
                'gap'=>'123 Test St, Oakland, California 94612',
                default=>"123 Test St\n\nOakland\nCA\n94612\nUS",
            };
            $store->write('UPDATE marketing_contacts SET custom_json=?,source=?,is_archived=?,deleted_at=? WHERE id=?',
                [json_encode([$field=>$location]),$source,(int)($kind==='archived'),$kind==='deleted'?'2020-01-01':null,$id]);
            if ($kind==='none') continue;
            for ($i=0;$i<24;$i++) {
                // The second connection gives twice in one month and misses the next.
                $when=$kind==='gap' && $i===8?$start->modify('+8 months -1 minute'):$start->modify("+$i months");
                $store->write("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label,frequency,gross_cents,fee_cents,payment_method)
                    VALUES(?,?,10.25,'manual','Fixture','one_time',1050,25,'card')",[$id,audienceGivingRuleInstant($when)]);
            }
        }
        $store->write("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label) VALUES(?,?,99,'manual','Fixture')",
            [$ids['steady'],audienceGivingRuleInstant($end)]);
        $ask=static function(string $prompt,array $overrides=[],array $previous=[]) use ($tools,$zone):array {
            $model=static function($base,$payload) use ($overrides) {
                $context=json_decode($payload['messages'][1]['content'],true,16,JSON_THROW_ON_ERROR);
                audienceHttpExpect(!str_contains(json_encode($payload),'@example.invalid'),'Only plan metadata is sent for giving analysis');
                $plan=array_replace($context['defaults'],$overrides);
                return ['done'=>true,'done_reason'=>'stop','message'=>['content'=>json_encode($plan)]];
            };
            return $tools->donationReply(['prompt'=>$prompt,'role'=>'editor','display_timezone'=>$zone->getName(),'previous_context'=>$previous],
                '',microtime(true)+20,null,$model);
        };
        $example='How many audience connections are in California and have a regular donation history for 2 years without any giving gaps?';
        $answer=$ask($example);
        $row=$answer['evidence']['tables'][0]['rows'][0]??[];
        audienceHttpExpect(($row['connections']??null)==='1' && $row['gifts']==='24' && $row['net']==='$246.00'
            && str_contains($answer['evidence']['scope_description'],'California') && str_contains($answer['summary'],'24 full months'),
            'Gap-free support intersects saved state with distinct local months, excludes archived/deleted records and observes midnight boundaries');
        $plan=$answer['conversation_state']['giving_plan'];
        $list=$ask('Who are the audience connections that are in California and have a regular monthly donation history for 2 years without any giving gaps?');
        audienceHttpExpect($list['evidence']['tables'][0]['total']===1
            && $list['conversation_state']['giving_plan']===array_replace($plan,['metric'=>'list']),
            'Asking who instead of how many uses the same population and does not require a recurring plan');
        $clarified=$ask('monthly frequency',[],['question'=>$example]);
        audienceHttpExpect($clarified['conversation_state']['giving_plan']===$plan,'A frequency reply resolves the original question');
        $extra=['metric'=>'list','schedule'=>'active','gift_type'=>'recurring']+$plan;
        $unrequested=$ask('Which California donors gave every month for the past two years?',$extra);
        audienceHttpExpect($unrequested['evidence']['tables'][0]['total']===1
            && $unrequested['conversation_state']['giving_plan']===$list['conversation_state']['giving_plan'],
            'Unrequested schedule and payment type restrictions from the planner cannot change the list');
        $active=$ask('Which California donors with active schedules gave every month for the past two years?',$extra);
        audienceHttpExpect($active['evidence']['tables'][0]['total']===0 && $active['conversation_state']['giving_plan']['schedule']==='active',
            'An explicit active schedule requirement is separate from giving history');
        $quarterly=$ask('How many connections in California gave every quarter for the last two years?');
        audienceHttpExpect($quarterly['conversation_state']['giving_plan']['cadence']==='quarter','Explicit quarterly cadence takes precedence over monthly');
        $again=$ask('Who are they?',['metric'=>'list']+$plan,audienceAiPreviousContext($example,$answer));
        audienceHttpExpect(!str_contains(json_encode($again),'@example.invalid')&&$again['evidence']['tables'][0]['rows']===[],
            'Only the selection and aggregate count are retained in history');
        [$id,$nonce]=$aiFixture('analytics');
        aiCoachCompleteRequest($conn,$id,$again,1);
        $requestId=$id;
        $path='?action=contacts&request_id='.$nonce.'&table_id=query_0_contacts&offset=0';
        $page=$aiApi(0,null,$path);
        $people=$page['data']['table']['rows']??[];
        audienceHttpExpect(count($people)===1 && $people[0]['email']==="gift-steady-$suffix@example.invalid"
            && $people[0]['net']==='$246.00' && $people[0]['lifetime']==='$345.00','Authenticated pagination replays the exact cohort and distinguishes current from lifetime totals');
        audienceHttpExpect($aiApi(1,null,$path)['status']===404,'Other users cannot open a saved donor list');
        $period=['period'=>'dates','start'=>$start->format('Y-m-d'),'end'=>$end->modify('-1 day')->format('Y-m-d')];
        $totals=$ask('Show net giving by state',['metric'=>'net','group_by'=>'state']+$period);
        $byState=array_column($totals['evidence']['tables'][0]['rows'],'net','label');
        audienceHttpExpect($byState===['CA'=>'$492.00','OR'=>'$246.00'],'State grouping reconciles imported full names with structured abbreviations');
        $trend=$ask('Show card processing fees by month',['metric'=>'fees','payment_method'=>'card','group_by'=>'month']+$period);
        $months=$trend['evidence']['tables'][0]['rows'];
        audienceHttpExpect(count($months)===24 && $months[7]['fees']==='$1.00' && $months[8]['fees']==='$0.50','Monthly totals honor local boundaries and exact cents');
        $first=$ask('Who gave for the first time?',['metric'=>'list','cohort'=>'first_time','top'=>2,
            'thresholds'=>[['field'=>'gifts','operator'=>'gte','value'=>'24'],['field'=>'net','operator'=>'gte','value'=>'246.00']]]+$period);
        audienceHttpExpect($first['evidence']['tables'][0]['total']===2,'Ranked lists enforce a cap after applying count and amount thresholds');
        $never=$ask('How many have never donated?',['cohort'=>'never','period'=>'all_time']);
        audienceHttpExpect($never['evidence']['tables'][0]['rows'][0]['connections']==='1','Connections without a gift are retained when requested');
        $retention=$ask('Donor retention rate',['metric'=>'retention','period'=>'dates','start'=>$start->modify('+12 months')->format('Y-m-d'),'end'=>$period['end']]);
        audienceHttpExpect(str_contains($retention['summary'],'3 of 3'),'Donor retention compares adjacent calendar periods');

        // One distant donor gave more, and the closest connection has never donated.
        $locations=['steady'=>'Charleston, SC', 'gap'=>'123 Test St, Savannah GA 31401',
            'oregon'=>"123 School St\n\nPort Royal\nSC\n29935-1234\nUS", 'none'=>'Beaufort, SC',
            'archived'=>'Beaufort, SC', 'deleted'=>'Beaufort, SC',
            'phoenix'=>'Phoenix, AZ', 'az2'=>'Mesa, AZ', 'az3'=>'Tucson, AZ', 'unknown'=>''];
        foreach ($locations as $kind=>$location) {
            if (!isset($ids[$kind])) {
                $ids[$kind]=$store->savePerson(['email'=>"gift-$kind-$suffix@example.invalid",'email_status'=>'non-subscribed']);
                $store->write("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label) VALUES(?,?,1,'manual','Fixture')",
                    [$ids[$kind],audienceGivingRuleInstant($start)]);
            }
            $store->write('UPDATE marketing_contacts SET custom_json=?,source=? WHERE id=?',[json_encode([$field=>$location]),$source,$ids[$kind]]);
        }
        $find=static fn(string $question,string $role='admin',array $prior=[])=>$tools->nearbyReply(
            ['prompt'=>$question,'role'=>$role,'display_timezone'=>'America/Chicago','previous_context'=>$prior],null);
        $beaufort='We are going to be in Beaufort, South Carolina next month; who are the 3 closest donors to there, and approximately how far away are each?';
        $near=$find($beaufort);
        audienceHttpExpect(!str_contains(json_encode($near),'@example.invalid') && $near['evidence']['tables'][0]['rows']===[]
            && str_contains($near['summary'],'6 of 7'),'Nearest donor history retains coverage without identities or unlocatable matches');
        [$nearId,$nearNonce]=$aiFixture('analytics');
        aiCoachCompleteRequest($conn,$nearId,$near,1);
        $nearPath='?action=contacts&request_id='.$nearNonce.'&table_id=query_0_contacts&offset=0';
        $nearRows=$aiApi(0,null,$nearPath)['data']['table']['rows'];
        audienceHttpExpect(array_column($nearRows,'location')===['Port Royal, SC','Savannah, GA','Charleston, SC']
            && array_column($nearRows,'distance')===['About 3 miles','About 35 miles','About 49 miles'],
            'Distance ordering crosses state lines, uses distinct donors and ranks by unrounded miles before limiting');
        audienceHttpExpect($aiApi(1,null,$nearPath)['status']===404,'Nearby rows belong to the request owner');
        $denied=false;
        try { audienceAiContactPage($tools,$near['evidence'],'query_0_contacts',0,10,'reviewer'); }
        catch (DomainException) { $denied=true; }
        audienceHttpExpect($denied && $find($beaufort,'reviewer')['interpretation']==='clarification','Reviewer access cannot disclose donor membership');
        $people=$find('Nearest 2 audience connections to Beaufort, SC','reviewer');
        $rows=audienceAiContactPage($tools,$people['evidence'],'query_0_contacts',0,10,'reviewer')['rows'];
        audienceHttpExpect(count($rows)===2 && $rows[0]['email']==="gift-none-$suffix@example.invalid" && $rows[0]['distance']==='Less than 1 mile',
            'Connection searches include non-donors without disclosing giving data');
        $phx=$find(str_replace(['Beaufort, South Carolina','3 closest'],['Phoenix, Arizona','5 closest'],$beaufort));
        $rows=audienceAiContactPage($tools,$phx['evidence'],'query_0_contacts',0,10,'admin')['rows'];
        audienceHttpExpect(count($rows)===5 && $rows[0]['location']==='Phoenix, AZ' && !str_ends_with($rows[4]['location'],', AZ'),
            'The five closest donors can include gifts older than the default report dates and donors in another state');
        $richPrompt='We are going to be in Phoenix, Arizona next month. Who are the 5 closest donors to there? Include their giving history (lifetime giving, number of gifts, largest gift amount, last gift amount). Include their distance from Phoenix. Rank donors by distance.';
        $rich=$find($richPrompt);
        $richRows=audienceAiContactPage($tools,$rich['evidence'],'query_0_contacts',0,10,'admin')['rows'];
        audienceHttpExpect(array_column($richRows,'email')===array_column($rows,'email') && array_column($richRows,'distance')===array_column($rows,'distance')
            && !str_contains(json_encode($rich),'@example.invalid') && !str_contains(json_encode($rich),'$1.00'),
            'Additional giving columns preserve nearest order without saving personal or financial rows');
        $detail=$find('Include their giving history','admin',audienceAiPreviousContext($beaufort,$near));
        $details=audienceAiContactPage($tools,$detail['evidence'],'query_0_contacts',0,10,'admin')['rows'];
        audienceHttpExpect($details[2]['gifts']==='25' && $details[2]['lifetime']==='$345.00' && $details[2]['largest']==='$99.00'
            && $details[2]['last_amount']==='$99.00' && $details[2]['distance']==='About 49 miles',
            'Adding giving history preserves the original location and calculates all requested fields');
        $restore=$find('donors','admin',['question'=>$richPrompt]);
        audienceHttpExpect($restore['evidence']['queries']===$rich['evidence']['queries'],
            'A one-word answer to an older clarification can recover location, count and requested columns');
        audienceHttpExpect($find('Show 3 nearest connections to Beaufort, SC with giving history','reviewer')['interpretation']==='clarification',
            'A connection list with financial columns still requires giving access');
        $which=$find('Closest three donors to Beaufort?');
        $resolved=$find('South Carolina','admin',audienceAiPreviousContext('Closest three donors to Beaufort?',$which));
        audienceHttpExpect($which['interpretation']==='clarification' && $resolved['evidence']['tables'][0]['total']===3,
            'A state follow-up resolves an ambiguous city without losing the requested list size');
        // The closest donor gave less than the two farther ones and an even larger donor is outside the radius.
        foreach (['gap'=>10, 'az2'=>1000] as $kind=>$amount)
            $store->write("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label) VALUES(?,?,?,'manual','Fixture')",
                [$ids[$kind],audienceGivingRuleInstant($start),$amount]);
        $visit='We will be in Beaufort, South Carolina next month. Who are the 2 largest donors within 50 miles of there? Include their lifetime giving, number of gifts, largest gift amount and last gift amount. Rank donors by distance.';
        $ranked=$find($visit);
        $selected=audienceAiContactPage($tools,$ranked['evidence'],'query_0_contacts',0,10,'editor')['rows'];
        audienceHttpExpect(array_column($selected,'location')===['Savannah, GA','Charleston, SC']
            && array_column($selected,'lifetime')===['$256.00','$345.00'] && str_contains($ranked['summary'],'2 of 3'),
            'Radius first, then top lifetime givers across state lines, then nearest first, regardless of giving order');
        $resorted=$find('Rank them by lifetime giving','admin',audienceAiPreviousContext($visit,$ranked));
        audienceHttpExpect(audienceAiContactPage($tools,$resorted['evidence'],'query_0_contacts',0,10,'admin')['rows']===array_reverse($selected),
            'Changing the display order preserves the selection, radius and origin');
        $short=$find('Top five donors within a 40-mile radius of Beaufort, SC');
        audienceHttpExpect($short['evidence']['tables'][0]['total']===2 && $short['conversation_state']['nearby']['limit']===5,
            'Do not fill an undersized list with donors outside the radius');
        audienceHttpExpect($find($visit,'reviewer')['interpretation']==='clarification','Lifetime ranking requires giving permissions');
    } finally {
        if (isset($nearId)) $store->write('DELETE FROM ai_coach_requests WHERE id=?',[$nearId]);
        if (isset($requestId)) $store->write('DELETE FROM ai_coach_requests WHERE id=?',[$requestId]);
        foreach ($ids as $id) $store->write('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
    }
})();
