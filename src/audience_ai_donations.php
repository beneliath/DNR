<?php
declare(strict_types=1);
require_once __DIR__.'/audience_ai_donation_period.php';
require_once __DIR__.'/audience_ai_donation_report.php';
require_once __DIR__.'/audience_giving.php';

function audienceAiDonationIntent(string $question, array $previous): bool
{
    $text=aiCoachNormalize($question);
    if (audienceAiUnavailableCampaignRevenue($question)) return false;
    if (preg_match('/^(?:daily|monthly|quarterly|weekly|yearly|annual(?:ly)?)(?: frequency)?$/',$text) && isset($previous['question'])
        && preg_match('/\b(donations?|gifts?|giving|donors?)\b/',aiCoachNormalize($previous['question']))) return true;
    if (preg_match('/\b(donors?|donations?|donat(?:ed?|es|ing)|gifts?|giving|gave|given|gives?(?! (?:me|us|a|an|advice|tips|some|more|your|the)\b)|givers?|contribut(?:e[ds]?|ing|ions?|ors?)|tith(?:es?|ing)|fundrais(?:ed?|ing|ers?)|pledges?|fees?|lapsed|financial support|money raised|raised funds|how much (?:did|have) we (?:raise|raised|receive|received|collect|collected)|net proceeds|payment methods?|recurring payments?)\b/',$text)) return true;
    if (empty($previous['state']['giving_plan']) || preg_match('/^(?:how many|list|show) (?:audience )?(?:connections|contacts|subscribers)\b/',$text)) return false;
    return !preg_match('/\b(campaigns?|open rates?|clicks?|emails? sent|automations?|forms?|flows?|newsletters?)\b/',$text)
        && (bool)preg_match('/^(what about|how about|and |now |of (them|those|these)|which (ones|of)|only |instead |make (it|that)|same |who |list |show |break |group |compare |by |how (many|much)|monthly|quarterly|weekly|yearly|annually|last |this )/',$text);
}

/** Isolate financial plans from general contact queries, including replays of saved answers. */
trait AudienceAiDonations
{
    use AudienceAiDonationReport;

    private const GIFT_OPTIONS=[
        'metric'=>['connections','gifts','net','average','per_donor','largest','smallest','gross','fees','retention','change','share','list','clarify'],
        'cohort'=>['donors','all','no_gifts','never','first_time','repeat','returning','retained','lapsed','increased','decreased'],
        'period'=>['selected','all_time','dates','last_days','last_weeks','last_months','last_quarters','last_years','this_week','this_month','this_quarter','this_year','previous_week','previous_month','previous_quarter','previous_year'],
        'cadence'=>['none','day','week','month','quarter','year'],
        'group_by'=>['none','day','week','month','quarter','year','state','source','email_status','language','email_domain','gift_type','gift_source','payment_method'],
        'gift_type'=>['any','recurring','one_time','unspecified'],
        'payment_method'=>['any','card','ach','cash','check','other','unspecified'],
        'gift_source'=>['any','manual','import','subsplash'],
        'schedule'=>['any','active','paused','canceled','failed','new','long_term','increased','decreased'],
        'rank_by'=>['net','gifts','largest','last_gift','first_gift','lifetime'],
    ];
    private const GIFT_THRESHOLDS=['gift','gifts','net','largest','lifetime','lifetime_gifts','first_gift','last_gift'];
    private const GIFT_OPERATORS=['gt'=>'>','gte'=>'>=','eq'=>'=','lte'=>'<=','lt'=>'<'];

    private function giftDefaults(): array
    {
        return array_map(static fn($options)=>$options[0],self::GIFT_OPTIONS)
            + ['length'=>0,'start'=>'','end'=>'','top'=>0,'search'=>'','filters'=>[],'thresholds'=>[]];
    }

    private function giftPayload(string $question, array $previous, string $today, string $correction): array
    {
        $choice=static fn(array $options)=>['type'=>'string','enum'=>$options];
        $schema=array_map($choice,self::GIFT_OPTIONS);
        $schema['length']=['type'=>'integer','minimum'=>0,'maximum'=>36500];
        $schema['top']=['type'=>'integer','minimum'=>0,'maximum'=>100];
        foreach (['start','end','search'] as $key) $schema[$key]=['type'=>'string'];
        $schema['filters']=$this->toolSpecification()['shapes'][0]['properties']['filters'];
        $schema['filters']['items']['required'][]='value';
        $schema['thresholds']=['type'=>'array','maxItems'=>5,'items'=>['type'=>'object','additionalProperties'=>false,
            'properties'=>['field'=>$choice(self::GIFT_THRESHOLDS),'operator'=>$choice(array_keys(self::GIFT_OPERATORS)),'value'=>['type'=>'string','pattern'=>'^[0-9]{1,13}([.][0-9]{1,2}|-[0-9]{2}-[0-9]{2})?$']],
            'required'=>['field','operator','value']]];
        $prior=$previous['state']['giving_plan']??null;
        if (!$prior && count($previous['queries']??[])===1 && in_array($previous['queries'][0]['tool']??'',['contacts','count'],true))
            $prior=array_intersect_key($previous['queries'][0],array_flip(['search','filters']));
        $instructions=<<<'TEXT'
Choose one read-only plan. The server calculates every result. Use the defaults for unspecified settings. Preserve every condition for follow-ups, replacing only explicitly changed criteria. Start fresh for a new question. Use metric clarify for unsupported requests or ambiguity. Never provide SQL. There is no campaign attribution, advice, external data or forecasting.
Connections means distinct people, gifts counts payments, average means per gift, net means total USD. Use list for who, names and top donors, top=0 for all. Group trends by calendar period. Share is the fraction of net giving by group. Change compares net totals to the preceding period. Retention counts donors in both periods divided by prior donors.
Donors gave in range. All includes non-donors. No_gifts means none in range. Never means no lifetime gifts. First_time means lifetime first gift in range, repeat means 2+ in range, returning gave before and during. Retained, lapsed, increased and decreased compare the preceding period. Use all for a schedule-only or lifetime-only filter. Schedules are current commitments. Gift_type recurring means payments explicitly marked recurring, NOT frequency of support.
Cadence requires gifts in EVERY complete calendar bucket. For regular, consecutive, consistent or gap-free giving assume month unless an explicit frequency is given. For monthly trend use group_by month and cadence none. A duration of two years uses last_years, length 2. Last year alone means previous_year. Use dates with inclusive YYYY-MM-DD start and end only for explicit dates. All-time/lifetime uses all_time. Otherwise use selected.
Put ALL connection filters together. Use address :us_state eq for US state, tag/group eq for named membership. Search only for a specific name or email. Use thresholds for gift amounts, counts, lifetime totals and first/last gift dates. gift applies to individual gifts. net applies to total per person in range. Use decimal dollars without currency symbols, integer counts or ISO dates.
Return exactly the keys in defaults as JSON, choosing ONLY the supplied allowed values. Do not compute dates for relative time. Always set start and end to empty strings unless period is dates. Relative periods this_year, previous_year etc. require length 0. Examples of changed settings (include all other settings from defaults in your answer):
"Who are our top 5 donors ever?" => metric list, period all_time, rank_by lifetime, top 5.
"How many have given every quarter for 3 years?" => metric connections, period last_years, length 3, cadence quarter, schedule any.
"Who donated last year but not this year?" => metric list, cohort lapsed, period this_year.
"How many subscribers gave $100 every month?" => cadence month, schedule any, filters [{"field":"email_status","operator":"eq","value":"subscribed"}], thresholds [{"field":"gift","operator":"gte","value":"100"}].
"How much did we raise by month last year?" => metric net, group_by month, period previous_year.
"Which donors gave $250 or more this year?" => metric list, period this_year, thresholds [{"field":"net","operator":"gte","value":"250"}].
"Average donation by method this year" => metric average, group_by payment_method, period this_year.
Never assume a location, contact field, schedule, or currency threshold that was not requested.
TEXT;
        $catalog=array_map(static fn($field)=>array_intersect_key($field,array_flip(['label','type','enum'])),$this->catalog());
        return $this->dialoguePayload($schema,$instructions,['question'=>$question,'today'=>$today,'fields'=>$catalog,
            'allowed'=>self::GIFT_OPTIONS,'threshold_fields'=>self::GIFT_THRESHOLDS,'threshold_operators'=>self::GIFT_OPERATORS,
            'defaults'=>$this->giftDefaults(),'selected'=>[$this->window['start'],$this->window['end']],
            'previous_question'=>$previous['question']??'','previous_plan'=>$prior,'correction'=>$correction],680);
    }

    /** Do not let a model substitute a recurring flag or a raw payment count for continuity. */
    private function giftCadence(string $text): ?string
    {
        if (preg_match('/\b(biweekly|bimonthly|fortnightly|every other|semi annually|twice (a|per))\b/',$text)) return null;
        if (preg_match('/\b(daily|every day|each day)\b/',$text)) return 'day';
        if (preg_match('/\b(weekly|monthly|quarterly|yearly|annual) (?:giving|donation) history\b/',$text,$m))
            return ['weekly'=>'week','monthly'=>'month','quarterly'=>'quarter','yearly'=>'year','annual'=>'year'][$m[1]];
        $regular=(bool)preg_match('/\b(regular(?:ly)?|consistent(?:ly)?|uninterrupted|consecutive|(?:no|without|without any) (?:giving )?(?:gaps?|breaks?)|gap free|never miss(?:ed|ing)?)\b/',$text);
        foreach (['week'=>'week','month'=>'month','quarter'=>'quarter','year'=>'(?:year|annual)'] as $unit=>$word) {
            if (preg_match('/\b(?:each|every|once a) '.$word.'\b|\bconsecutive '.$word.'s\b/',$text)
                || (($regular||preg_match('/\b(?:gave|donated|give|donate|giving|contribute|contributed) '.$word.'ly\b/',$text))
                    && preg_match('/\b'.$word.'ly\b/',$text))) return $unit;
        }
        return $regular?'month':null;
    }

    private function giftRegionField(): string
    {
        $fields=array_keys(array_filter($this->fields,static fn($field)=>$field['type']==='region'));
        if (count($fields)!==1) throw new InvalidArgumentException('Which saved mailing address field should I use for the state?');
        return $fields[0];
    }

    /** Only fully understood requests bypass planning. Extra criteria go to the structured planner. */
    private function directGiftPlan(string $text, array $previous=[]): ?array
    {
        $plan=$this->giftDefaults();
        $prior=$previous['state']['giving_plan']??null;
        if (preg_match('/^(?:(?:make (?:it|that)|what about|use) )?(daily|weekly|monthly|quarterly|yearly|annual|annually)(?: frequency| instead)?$/D',$text,$match)) {
            // A frequency can also answer a clarification from an older conversation.
            if (!$prior && !empty($previous['question'])) $prior=$this->directGiftPlan(aiCoachNormalize($previous['question']));
            if ($prior) return array_replace($prior,['cadence'=>match ($match[1]) {
                'daily'=>'day','weekly'=>'week','monthly'=>'month','quarterly'=>'quarter',default=>'year',
            }]);
        }
        if ($prior && preg_match('/^(?:what about|how about|and) (?:in )?([a-z ]+)$/D',$text,$match)) {
            $code=normalizeAddressRegion('US',$match[1]);
            if (isset(addressRegionChoices('US')[$code??''])) {
                $region=$this->giftRegionField();
                $prior['filters']=array_values(array_filter($prior['filters'],static fn($filter)=>$filter['field']!==$region));
                $prior['filters'][]=['field'=>$region,'operator'=>'eq','value'=>$code];
                return $prior;
            }
        }
        if ($prior && in_array($text,['who are they','list them','show them','show their names','show me the list','which ones'],true))
            return array_replace($prior,['metric'=>'list','group_by'=>'none']);
        if ($prior && in_array($text,['how much did they give','how much did they donate','how much did they give in total'],true))
            return array_replace($prior,['metric'=>'net','top'=>0,'group_by'=>'none']);
        if (preg_match('/^(how much did|how many) (first time|returning|repeat) donors (?:give |gave )?(this|last) (year|quarter|month|week)$/D',$text,$m))
            return array_replace($plan,['metric'=>$m[1]==='how many'?'connections':'net','cohort'=>str_replace(' ','_',$m[2]),'period'=>($m[3]==='this'?'this_':'previous_').$m[4]]);
        $number='(?:[1-9][0-9]{0,3}|one|two|three|four|five|six|seven|eight|nine|ten|twelve)';
        $people='(?:audience )?(?:connections|contacts|donors|people|supporters)(?: that| who)?';
        $history='(?:have (?:a )?(?:regular |consistent |uninterrupted )?(?:monthly |quarterly |weekly |yearly |annual )?(?:donation|giving) history|(?:have )?(?:given|gave|donated|give|contributed)(?: (?:regularly|consistently|monthly|weekly|quarterly|yearly|annually|every (?:month|week|quarter|year)))?)';
        $output='(?:how many|which|who are|list|show(?: me)?) (?:of our |our |all |the )?';
        if (!preg_match('/^'.$output.$people.'(?: (?:are )?(?:in|from) ([a-z ]+?) (?:and |who |that )?| )'.$history.' (?:for |over |in )?(?:the )?(?:last |past )?('.$number.') (years?|months?|weeks?|quarters?)(?: (?:with no|without|without any) (?:giving )?gaps?)?$/D',$text,$m)) return null;
        $cadence=$this->giftCadence($text);
        if (!$cadence) return null;
        if ($m[1]!=='') {
            $code=normalizeAddressRegion('US',$m[1]);
            if (!isset(addressRegionChoices('US')[$code??''])) return null;
            $plan['filters'][]=['field'=>$this->giftRegionField(),'operator'=>'eq','value'=>$code];
        }
        $n=['one'=>1,'two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6,'seven'=>7,'eight'=>8,'nine'=>9,'ten'=>10,'twelve'=>12][$m[2]]??(int)$m[2];
        return array_replace($plan,['metric'=>str_starts_with($text,'how many')?'connections':'list',
            'cadence'=>$cadence,'period'=>'last_'.rtrim($m[3],'s').'s','length'=>$n]);
    }

    /** Payment history, a payment's type and a current commitment are independent facts. */
    private function groundGiftPlan(array $plan, string $text, array $previous): array
    {
        $prior=$previous['state']['giving_plan']??[];
        $continuing=$prior && preg_match('/^(?:of (them|those|these)|which ones|who are they|how (many|much) (of|did) (those|they|them)|what about|how about|and |show (?:me )?(?:them|their)|list them|instead |now |same |only |break |group |make )/',$text);
        if (!preg_match('/\b(schedules?|scheduled|plans?|commitments?|pledges?|automatic|autopay|auto pay|active recurring|paused|cancell?ed|failed)\b/',$text))
            $plan['schedule']=$continuing?$prior['schedule']:'any';
        if (!preg_match('/\b(recurring|one time|non recurring|gift type|unspecified|unknown type)\b/',$text))
            $plan['gift_type']=$continuing?$prior['gift_type']:'any';
        if ($plan['metric']==='share' && $plan['group_by']==='gift_type') $plan['gift_type']='any';
        if (preg_match('/^who (?:are|gave|donated|has|have|contributed)\b/',$text)) $plan['metric']='list';
        if (preg_match('/\blast (year|quarter|month|week)\b.*\b(?:not|didn t|haven t|but no|without)\b.*\bthis \1\b/',$text,$match)) {
            $plan['period']='this_'.$match[1];
            $plan['cohort']='lapsed';
            $plan['length']=0;
            $plan['start']=$plan['end']='';
        }
        return $plan;
    }

    private function validateGiftPlan(array $plan): array
    {
        $defaults=$this->giftDefaults();
        if (array_diff_key($plan,$defaults)||array_diff_key($defaults,$plan)) throw new InvalidArgumentException('Choose the supported giving fields only.');
        foreach (self::GIFT_OPTIONS as $key=>$options) {
            if (!in_array($plan[$key],$options,true)) throw new InvalidArgumentException('Choose a supported giving measure or filter.');
        }
        foreach (['length','top'] as $key) {
            if (!is_int($plan[$key])||$plan[$key]<0||$plan[$key]>($key==='top'?100:36500)) throw new InvalidArgumentException('Choose a valid duration or list size.');
        }
        if (($plan['length']>0)!==str_starts_with($plan['period'],'last_')) throw new InvalidArgumentException('Use a duration only with a rolling period.');
        if ($plan['period']==='dates') {
            foreach (['start','end'] as $key) if (!is_string($plan[$key])||!audienceValidDate($plan[$key])) throw new InvalidArgumentException('Choose a start and end date.');
        } elseif ($plan['start']!==''||$plan['end']!=='') throw new InvalidArgumentException('Use dates or a relative period.');
        if ($plan['metric']==='list' && $plan['group_by']!=='none' || $plan['metric']!=='list' && $plan['top'])
            throw new InvalidArgumentException('Choose either a ranked donor list or a grouped report.');
        if ($plan['metric']==='share' && $plan['group_by']==='none') throw new InvalidArgumentException('How should I break down the share of giving?');
        if ($plan['metric']==='retention' && ($plan['group_by']!=='none'||!in_array($plan['cohort'],['all','donors','retained'],true)||$plan['cadence']!=='none'||$plan['thresholds']))
            throw new InvalidArgumentException('For a retention rate, choose a connection population and dates without current giving requirements.');
        if (in_array($plan['metric'],['change','retention'],true)&&$plan['group_by']!=='none')
            throw new InvalidArgumentException('Choose one population for a period comparison.');
        if ($plan['cadence']!=='none' && in_array($plan['cohort'],['never','no_gifts','lapsed'],true))
            throw new InvalidArgumentException('Choose continuous support or missing gifts for the period.');
        if (!is_array($plan['thresholds'])||!array_is_list($plan['thresholds'])||count($plan['thresholds'])>5)
            throw new InvalidArgumentException('Choose up to five giving conditions.');
        foreach ($plan['thresholds'] as $test) {
            if (!is_array($test)||count($test)!==3||!in_array($test['field']??null,self::GIFT_THRESHOLDS,true)
                ||!in_array($test['operator']??null,array_keys(self::GIFT_OPERATORS),true)||!is_string($test['value']??null))
                throw new InvalidArgumentException('Choose a supported giving condition.');
            $valid=match ($test['field']) {
                'first_gift','last_gift'=>audienceValidDate($test['value']),
                'gifts','lifetime_gifts'=>preg_match('/^\d{1,10}$/D',$test['value']),
                default=>preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D',$test['value']),
            };
            if (!$valid) throw new InvalidArgumentException('Use whole counts, USD amounts with up to two decimal places or dates.');
        }
        if ($plan['group_by']==='state') $this->giftRegionField();
        $query=$this->validate(['queries'=>[['tool'=>'count','field'=>'','filters'=>$plan['filters'],'search'=>$plan['search'],'limit'=>1]]])[0];
        $plan['filters']=$query['filters'];
        return $plan;
    }

    private function checkGivingMeaning(array $plan, string $text, array $previous): void
    {
        if (preg_match('/\b(biweekly|bimonthly|fortnightly|every other|semi annually|twice (a|per))\b/',$text))
            throw new InvalidArgumentException('For continuous support, choose daily, weekly, monthly, quarterly or annual giving.');
        $cadence=$this->giftCadence($text);
        if ($cadence && $plan['cadence']!==$cadence && ($plan['group_by']!==$cadence || preg_match('/\b(gaps?|continuous|regular|consecutive|without)\b/',$text)))
            throw new InvalidArgumentException("Check for a gift in every complete $cadence.");
        if (preg_match('/\b(?:in|from) (?:the state of )?([a-z]+(?: [a-z]+){0,2})\b/',$text,$match)) {
            $words=explode(' ',$match[1]);
            while ($words) {
                $code=normalizeAddressRegion('US',implode(' ',$words));
                if (isset(addressRegionChoices('US')[$code??'']) && !in_array(implode(' ',$words),['in','or','me','hi','id','de','as','ok','ne'],true)) {
                    foreach ($plan['filters'] as $filter) {
                        if ($this->fields[$filter['field']]['type']==='region' && normalizeAddressRegion('US',$filter['value'])===$code) break 2;
                    }
                    throw new InvalidArgumentException('Include the requested state using the saved address state field.');
                }
                array_pop($words);
            }
        }
        $prior=$previous['state']['giving_plan']??null;
        if ($prior && preg_match('/^(who are they|list them|show (me )?(them|their names)|which ones|of (those|them|these)|how much did they)\b/',$text)) {
            foreach (['filters','thresholds'] as $key) foreach ($prior[$key] as $constraint) {
                if (!in_array($constraint,$plan[$key])) throw new InvalidArgumentException('Keep the preceding population filters.');
            }
        }
    }

    public function donationReply(array $request, string $base, float $deadline, ?callable $cancelled, callable $transport): array
    {
        $question=$request['prompt'];
        $previous=$request['previous_context']??[];
        $metrics=['route'=>'audience-ai','model_calls'=>0];
        $state=audienceAiDialogueState($previous);
        $timezone=$this->window['timezone']??$request['display_timezone']??'UTC';
        $today=(new DateTimeImmutable('now',new DateTimeZone($timezone)))->format('Y-m-d');
        $text=aiCoachNormalize($question);
        audienceAiRequireGivingAccess($request['role']);
        $plan=null;
        $correction='';
        for ($attempt=0;$attempt<2;$attempt++) {
            if ($cancelled && $cancelled()) throw new AiCoachModelFailure('cancelled');
            try {
                $plan=$this->directGiftPlan($text,$previous);
                if (!$plan) {
                    $payload=$this->giftPayload($question,$previous,$today,$correction);
                    $metrics['model_calls']++;
                    $metrics['steps'][$attempt]=[];
                    $plan=aiCoachDecodeObject($transport($base,$payload,$deadline,$cancelled,$metrics['steps'][$attempt]));
                    if (($plan['metric']??'clarify')!=='clarify' && !array_diff_key($this->giftDefaults(),$plan))
                        $plan=$this->groundGiftPlan($plan,$text,$previous);
                }
                $plan=$this->validateGiftPlan($plan);
                if ($plan['metric']==='clarify') {
                    $correction='I can check posted gifts, donor history and current schedules against saved connection details. Which measure, group and dates should I use?';
                    break;
                }
                $this->checkGivingMeaning($plan,$text,$previous);
                $period=audienceAiDonationPeriod($plan,$this->window,$timezone,$today);
                $correction='';
                break;
            } catch (InvalidArgumentException $error) {
                $correction=$error->getMessage();
                if (!$metrics['model_calls'] || $deadline-microtime(true)<5) break;
            }
        }
        if ($correction!=='') {
            $reply=audienceAiClarificationReply($correction,$this->window,$metrics,$metrics['model_calls']);
            if (isset($previous['state']['giving_plan'])) $state['giving_plan']=$previous['state']['giving_plan'];
        } else {
            if ($cancelled && $cancelled()) throw new AiCoachModelFailure('cancelled');
            $reply=$this->giftReport($plan,$period,$today,$metrics,$cancelled);
            $state['queries']=[];
            $state['giving_plan']=$plan;
        }
        $state['turns'][]=['question'=>$question,'response'=>$reply['summary']];
        $state['turns']=array_slice($state['turns'],-6);
        return $reply+['conversation_state'=>$state];
    }
}
