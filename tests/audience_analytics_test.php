<?php
declare(strict_types=1);
require_once __DIR__.'/../src/audience_helpers.php';require_once __DIR__.'/../src/audience_analytics.php';
$checks=0;$expect=static function(bool $condition,string $message)use(&$checks):void{if(!$condition)throw new RuntimeException($message);$checks++;};
$now=new DateTimeImmutable('2026-10-17T22:00:00Z');
$presets=audienceAnalyticsPresets($now);
foreach ([7,30,90,365] as $days) {
    $window=audienceAnalyticsWindow($presets[$days],$now);
    $expect($window['end']==='2026-10-17' && $window['days']===$days,"Last $days days includes today and spans exactly $days calendar dates");
}
$expect($presets['week']['start']==='2026-10-04'&&$presets['week']['end']==='2026-10-10','Calendar week is Sunday through Saturday');
$expect($presets['month']['start']==='2026-09-01'&&$presets['month']['end']==='2026-09-30','Previous calendar month is exact');
$expect($presets['quarter']['start']==='2026-07-01'&&$presets['quarter']['end']==='2026-09-30','Previous quarter is exact');
$expect($presets['qtd']['end']==='2026-10-16'&&$presets['ytd']['start']==='2026-01-01','Partial calendar presets stop yesterday');
$window=audienceAnalyticsWindow(['start'=>'2026-09-17','end'=>'2026-10-16'],$now);
$expect($window['days']===30&&$window['previous_from']==='2026-08-18 00:00:00'&&$window['previous_until']==='2026-09-17 00:00:00','Comparison interval is adjacent, equal and half open');
$long=audienceAnalyticsWindow(['start'=>'2020-01-01','end'=>'2026-10-17'],$now);
$expect($long['days']>366&&$long['days']<3660,'Multi-year report windows are supported');
$expect(audienceAnalyticsRate(1,0)===null&&audienceAnalyticsRate(1,4)===25.0,'Zero denominators remain unknown');
$expect(str_contains(audienceAnalyticsTrend(36,30,'accepted'),'Up 20.0%'),'Count change uses relative percentage');
$expect(str_contains(audienceAnalyticsTrend(50,40,'open_rate'),'Up 25.0%'),'Rate change also uses relative percentage');
foreach (['accepted','open_rate','unsubscribe_rate','unsubscribed','bounce_rate','bounced'] as $metric) {
    $expect(str_contains(audienceAnalyticsTrend(2,1,$metric),'mm-trend-up'),$metric.' increases use the up color');
    $expect(str_contains(audienceAnalyticsTrend(0,1,$metric),'mm-trend-down'),$metric.' decreases use the down color');
    $expect(!str_contains(audienceAnalyticsTrend(1,1,$metric),'mm-trend-'),$metric.' stays neutral when unchanged');
}
$expect(str_contains(audienceAnalyticsTrend(-2,-4,'net'),'Up 50.0%'),'A smaller net loss is an increase');
$expect(str_contains(audienceAnalyticsTrend(-6,-4,'net'),'Down 50.0%'),'A larger net loss is a decrease');
$expect(!str_contains(audienceAnalyticsTrend(10,0,'accepted'),'<svg'),'Missing baseline never invents an infinite trend');
$expect(!str_contains(audienceAnalyticsTrend(20,10,'accepted',false),'<svg'),'Disabled comparison has no trend');
$failed=false;try{audienceAnalyticsWindow(['messages'=>['1 OR 1=1']],$now);}catch(InvalidArgumentException){$failed=true;}$expect($failed,'Message selector IDs are strictly typed');
$d=audienceAnalyticsReportDefinition(['dataset'=>'email','columns'=>['accepted','click_rate'],'plots'=>['click_rate']]);
$expect($d['dimension']==='campaign'&&$d['plots']===['click_rate'],'Custom report metrics and plots are explicit');
foreach([['dataset'=>'invented'],['dimension'=>'recipient-email'],['columns'=>[]],['columns'=>['password']],['plots'=>['accepted','delivered','opens']],['columns'=>['opens'],'plots'=>['accepted']]]as$bad){$failed=false;try{audienceAnalyticsReportDefinition($bad);}catch(InvalidArgumentException){$failed=true;}$expect($failed,'Unsupported report definitions are rejected');}
$failed=false;try{audienceAnalyticsWindow(['segment'=>['1']],$now);}catch(InvalidArgumentException){$failed=true;}$expect($failed,'Malformed segment selectors are rejected');
foreach([['origin'=>'mailchimp'],['source_audience'=>'Original provider audience'],['bots'=>'exported']]as$removed){$failed=false;try{audienceAnalyticsWindow($removed,$now);}catch(InvalidArgumentException){$failed=true;}$expect($failed,'Removed analytics sources cannot be relabelled as native results');}
$expect(audienceAnalyticsWindow(['origin'=>'native'],$now)===audienceAnalyticsWindow([],$now),'Existing native analytics bookmarks remain supported');
$client=audienceAnalyticsClientEvidence('Mozilla/5.0 (iPhone) Safari/604.1','IL','https://example.test/news?email=private@example.test#token');
$expect($client===['device'=>'Smartphone','client'=>'Mobile Safari','os'=>'iOS','country'=>'IL','link_label'=>'example.test/news'],'Tracking evidence retains classification names and strips URL queries/fragments');
$expect(audienceAnalyticsClientEvidence('',null)['country']==='Unknown','Missing location is never inferred');
$calculator=new class { use AudienceAnalytics; };
$example=$calculator->analyticsTotals([['accepted'=>100,'delivered'=>90,'failed'=>10,'opens'=>45,'clicks'=>9,'receipt'=>100]]);
$expect($example['open_rate']===50.0&&$example['click_rate']===10.0,'Engagement rates use accepted minus failed deliveries');
$pending=$calculator->analyticsTotals([['accepted'=>100,'delivered'=>90,'opens'=>45,'clicks'=>9,'receipt'=>90]]);
$expect($pending['successful']===100&&$pending['awaiting_receipt']===10,'Pending receipts are explicit and remain provisional');
$empty=$calculator->analyticsTotals([['accepted'=>1,'failed'=>1,'receipt'=>1]]);
$expect($empty['open_rate']===null,'An entirely failed cohort has no engagement denominator');
echo "Analytics window and trend validation passed ($checks checks).\n";
