<?php
declare(strict_types=1);
require_once __DIR__.'/audience_ai_locations.php';

/** Resolve a geographic request before a general report can mistake it for a statewide ranking. */
trait AudienceAiNearby
{
    public function nearbyReply(array $request, ?callable $cancelled): ?array
    {
        $question = $request['prompt'];
        $text = aiCoachNormalize($question);
        $previous = $request['previous_context'] ?? [];
        $prior = $previous['state']['nearby'] ?? null;
        $near = '/\b(closest|nearest|nearby|near|proximity|how far|distances?|\d+(?: \d+)? ?(?:miles?|mi))\b/';
        $groupAnswer = preg_match('/^(?:just |only |all |the )?(?:donors|(?:audience )?connections|contacts)(?: please| only| instead)?$/D', $text);
        // Older clarification replies did not carry a plan. Recover the original geographic request.
        if (!$prior && $groupAnswer && preg_match($near, aiCoachNormalize($previous['question'] ?? ''))) {
            $question = $previous['question'];
        }
        $queryText = aiCoachNormalize($question);
        $distance = preg_match($near, $queryText);
        $people = preg_match('/\b(connections?|contacts?|people|members?|subscribers?|donors?|givers?|supporters?|contributors?|who|gave|donated)\b/', $queryText);
        $details = preg_match('/\b((?:giving|gift|donation) histor(?:y|ies)|lifetime|number of (?:donations|gifts)|gift count|(?:biggest|largest|last|latest|most recent|total) (?:giving|gifts?|donations?))\b/', $queryText);
        $orderOnly = preg_match('/^(?:now |please )?(?:rank|order|sort|list|show)(?: them| these| those| the donors| donors| results)? by (?:distance|(?:lifetime |total )?giving)$/', $text);
        $follow = $prior && ($groupAnswer || $orderOnly || isset($prior['awaiting'])
            || preg_match('/^(?:and |what about |how about |instead |make (?:it|that) |now |within |show (?:me )?(?:their |the nearest |the closest )|include |add )/', $text));
        if (!($distance && ($people || $prior)) && !$follow) return null;
        if (!$distance && $follow && !$details && !$orderOnly && preg_match('/\b(giving|campaigns?|gifts?|donations?|rates?|total|average|highest|largest)\b/', $text)) return null;

        $donors = (bool)preg_match('/\b(donors?|givers?|contributors?|donated|gave)\b/', $text);
        if (!$donors && !preg_match('/\b(connections?|contacts?|people|members?|subscribers?)\b/', $text))
            $donors = $prior['donors'] ?? (($this->window['dataset'] ?? '') === 'giving');
        $numbers = ['one'=>1,'two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6,'seven'=>7,'eight'=>8,'nine'=>9,'ten'=>10];
        $n = '(\d{1,4}|'.implode('|', array_keys($numbers)).')';
        // "Largest donors ... rank by distance" selects by lifetime giving first.
        // Requesting the largest gift column alone must never change membership.
        $largest = (bool)preg_match('/\b(?:(?:largest|biggest|most generous|top(?: '.$n.')?) (?:donors?|givers?|contributors?)|(?:highest|largest|most) (?:lifetime |total )?giving|gave the most)\b/', $queryText);
        if ($follow && $donors && !preg_match('/\b(?:nearest|closest)\b/', $queryText)) $largest = $largest || !empty($prior['largest']);
        $donors = $donors || $largest;
        $distanceOrder = $follow ? ($prior['distance_order'] ?? !$largest) : !$largest;
        if (preg_match('/\b(?:by (?:approximate )?distance|(?:nearest|closest) first|nearest to farthest)\b/', $queryText)) $distanceOrder = true;
        elseif (preg_match('/\bby (?:lifetime |total )?giving\b/', $queryText)) $distanceOrder = false;
        $history = $details || $largest || !$distanceOrder || ($follow && !empty($prior['history']));
        $clarify = fn(string $message) => audienceAiClarificationReply($message, $this->window, [], 0);
        if (($donors || $history) && !audienceAiCanAnalyzeGiving($request['role']))
            return $clarify('Giving analysis requires an editor or administrator.');
        $text = $queryText;
        if (preg_match('/\b(?:driving|drive time|walking|by road|travel time|kilometers?|km)\b/', $text))
            return $clarify('I can estimate straight-line miles from a US city or ZIP code. Driving and walking routes are unavailable.');
        if (str_contains($question, '$') || preg_match('/\b(tagged|recurring|monthly|non donors?|never donated|last year|last month|unsubscribed)\b/', $text))
            return $clarify('This distance search supports current connections, subscribers and donors. I can show giving history, but can’t apply the extra filter in this request.');

        $limit = $follow ? $prior['limit'] : (preg_match('/\b(connections|contacts|people|members|subscribers|donors|givers|supporters|contributors)\b/', $text) ? 5 : 1);
        if (preg_match('/\b'.$n.' (?:closest|nearest|nearby|largest|biggest|most generous|(?:audience )?(?:connections?|contacts?|people|members?|subscribers?|donors?|givers?|supporters?|contributors?))\b/', $text, $m)
            || preg_match('/\b(?:closest|nearest|top|make it|make that) '.$n.'\b/', $text, $m)) {
            $limit = $numbers[$m[1]] ?? (int)$m[1];
        }
        $radius = $follow ? $prior['radius'] : null;
        if (preg_match('/\b(?:within|under|up to|less than|no more than)\s+(?:a\s+)?(\d+(?:\.\d+)?)\s*[-–]?\s*(?:miles?|mi)\b|\b(\d+(?:\.\d+)?)\s*[-–]?\s*(?:miles?|mi)\s+radius\b/i', $question, $m)) {
            $radius = (float)($m[2] ?? $m[1]);
            if ($radius <= 0) return $clarify('How many miles from the reference location should I include?');
        } elseif (preg_match('/\b\d+ ?(?:miles?|mi)\b/', $text)) return $clarify('What maximum radius should I use in miles?');
        if ($limit < 1 || $limit > 100) return $clarify('How many nearby matches should I show? Choose between 1 and 100.');
        $plan = ['tool'=>'nearby', 'donors'=>$donors, 'limit'=>$limit, 'radius'=>$radius, 'history'=>$history,
            'largest'=>$largest, 'distance_order'=>$distanceOrder];
        $locations = AudienceAiLocations::index();
        try {
            if ($follow && isset($prior['awaiting'])) {
                $hint = normalizeAddressRegion('US', $text);
                $origin = $hint ? $locations->origin($previous['question'], $hint) : $locations->origin($question);
            } elseif (isset($prior['origin']) && ($groupAnswer || $orderOnly || ($follow && $details && !$distance)
                || preg_match('/^(?:(?:how about|what about|now|show|and|instead|make it|make that) )?(?:the |all |just |only |closest |nearest |audience |\d+ )*(?:connections|contacts|donors|people|within \d+ miles|\d+)(?: instead)?$/', $text))) {
                $origin = $prior['origin'];
            } else {
                $origin = $locations->origin($question);
            }
        } catch (InvalidArgumentException $error) {
            return $clarify($error->getMessage()) + ['conversation_state'=>['version'=>1, 'nearby'=>$plan+['awaiting'=>true]]];
        }
        $plan['origin'] = $origin;
        if (!$this->nearbyAddresses()) return $clarify('There is no saved mailing address field for this audience. I can’t measure distances from email activity.');
        $plan['subscribed'] = (bool)preg_match('/\b(subscribers?|subscribed)\b/', $text) || ($follow && !$groupAnswer && !empty($prior['subscribed']));
        if ($donors) {
            $dashboard = ($this->window['dataset'] ?? '') === 'giving';
            $zone = new DateTimeZone($this->window['timezone'] ?? $request['display_timezone'] ?? 'UTC');
            $plan['from'] = $dashboard ? $this->window['start'] : null;
            $plan['through'] = $dashboard ? $this->window['end'] : (new DateTimeImmutable('today', $zone))->format('Y-m-d');
            $plan['timezone'] = $zone->getName();
        }
        $result = $this->nearest($plan, $request['role'], $cancelled);
        $count = count($result['matches']);
        $noun = $donors ? 'donor' : 'connection';
        $place = $origin[0];
        $summary = $count ? 'The closest '.$noun.' is '.self::nearbyMiles($result['matches'][0]['miles']).' from '.$place.'.'
            : 'No '.$noun.'s with a usable location matched this search.';
        if ($count && ($largest || !$distanceOrder)) {
            $summary = 'Selected '.$count.' of '.number_format($result['in_range']).' matching '.$noun.($result['in_range']===1?'':'s')
                .($largest ? ' by highest lifetime giving' : ' by proximity').'. '
                .($distanceOrder ? 'The nearest is listed first.' : 'The highest lifetime giver is listed first.');
        }
        $summary .= ' I could locate '.number_format($result['located']).' of '.number_format($result['eligible']).' '.$noun.($result['eligible']===1?'':'s').'.';
        $scope = ['Straight-line miles from '.$place, 'Current connections across all states'];
        if ($radius !== null) $scope[] = "Within $radius miles";
        if ($this->window['source'] ?? '') $scope[] = 'Signup source = '.$this->window['source'];
        if ($plan['subscribed']) $scope[] = 'Subscribed only';
        if ($donors) $scope[] = 'Posted gifts '.($plan['from'] ? 'from '.$plan['from'].' ' : '').'through '.$plan['through'].' ('.$plan['timezone'].')';
        $tables = [];
        if ($count) {
            $labels = ['name'=>'Name', 'location'=>'Mailing area', 'distance'=>'Approx. distance'];
            if ($history) $labels += ['lifetime'=>'Lifetime giving', 'gifts'=>'Gifts', 'largest'=>'Largest gift', 'last_amount'=>'Last gift'];
            $labels['email'] = 'Email';
            $title = $largest ? "Top $count by lifetime giving near ".$place : ($count===1?'Closest '.$noun:"$count closest ".$noun.'s').' to '.$place;
            if ($largest || !$distanceOrder) $title .= $distanceOrder ? ' · Nearest first' : ' · Highest giving first';
            $tables[] = ['id'=>'query_0_contacts', 'title'=>$title,
                'columns'=>array_map(static fn($key,$label)=>compact('key','label'), array_keys($labels), $labels),
                'rows'=>[], 'total'=>$count];
        }
        $skipped = $result['eligible'] - $result['located'];
        $limitations = ['Distances are estimates between area centers, not driving distances. Records in the same area may tie.',
            'Lists use current records when opened. Location data adapted from GeoNames (www.geonames.org), CC BY 4.0.'];
        if ($history) $limitations[] = 'Gift counts and USD amounts cover all posted gifts. The last gift uses the most recent donation date.';
        $calculations = ['Distance'=>'Uses the first usable saved US mailing ZIP or city and state. Distance comparisons use straight-line miles before rounding.'];
        if ($largest) $calculations['Selection'] = 'After applying the location and eligibility filters, donors are selected by lifetime net giving. The nearer donor wins a tie.';
        if ($skipped) array_unshift($limitations, number_format($skipped).' excluded because a US mailing location could not be determined.');
        return ['purpose'=>'audience-ai','mode'=>'analytics','operation'=>'analyze','interpretation'=>'calculated',
            'summary'=>$summary,'observations'=>[],'recommendations'=>[],'reason'=>'','message'=>'Answer ready',
            'telemetry'=>['route'=>'audience-ai','model_calls'=>0],
            'conversation_state'=>['version'=>1,'nearby'=>$plan],
            'evidence'=>['window'=>$this->window,'scope_description'=>implode(' · ', $scope),'facts'=>[],'series'=>[],
                'calculations'=>$calculations,
                'limitations'=>$limitations,'tables'=>$tables,'queries'=>[$plan],'includes_samples'=>false]];
    }

    private static function nearbyMiles(float $miles): string
    {
        if ($miles < 1) return 'less than 1 mile';
        $rounded = round($miles);
        return 'about '.number_format($rounded).($rounded === 1.0 ? ' mile' : ' miles');
    }

    private function nearbyAddresses(): array
    {
        return array_column(array_filter($this->fields, static fn($field) => $field['type'] === 'address'), 'sql');
    }

    /** Keep only the best N matches across keyset batches. Never send addresses to the model. */
    private function nearest(array $plan, string $role, ?callable $cancelled): array
    {
        if (!audienceAiCanAccess($role, 'analytics')) throw new DomainException('Connection results are unavailable.');
        $largest = !empty($plan['largest']);
        $distanceOrder = $plan['distance_order'] ?? true;
        if ($plan['donors'] || !empty($plan['history']) || $largest || !$distanceOrder) audienceAiRequireGivingAccess($role);
        $fields = $this->nearbyAddresses();
        if (!$fields || !is_int($plan['limit']) || $plan['limit'] < 1 || $plan['limit'] > 100)
            throw new InvalidArgumentException('The location search is unavailable.');
        $selection = implode(', ', array_map(static fn($sql, $i) => "($sql) AS address_$i", $fields, array_keys($fields)));
        if ($largest || !$distanceOrder) {
            $selection .= ', (SELECT COALESCE(SUM(CAST(g.amount*100 AS SIGNED)),0) FROM marketing_donations g WHERE g.contact_id=c.id) AS lifetime';
        }
        [$where, $params] = $this->scope(['filters'=>[], 'search'=>'']);
        if ($plan['subscribed']) $where .= " AND c.email_status='subscribed'";
        if ($plan['donors']) {
            $where .= ' AND EXISTS (SELECT 1 FROM marketing_donations d WHERE d.contact_id=c.id AND d.donated_at<?';
            $params[] = audienceGivingRuleInstant(audienceGivingRuleDay($plan['through'], $plan)->modify('+1 day'));
            if ($plan['from']) {
                $where .= ' AND d.donated_at>=?';
                $params[] = audienceGivingRuleInstant(audienceGivingRuleDay($plan['from'], $plan));
            }
            $where .= ')';
        }
        $locations = AudienceAiLocations::index();
        $heap = new SplPriorityQueue();
        $eligible = $located = $inRange = $last = 0;
        do {
            if ($cancelled && $cancelled()) throw new AiCoachModelFailure('cancelled');
            $rows = $this->store->all("SELECT /*+ MAX_EXECUTION_TIME(5000) */ c.id,$selection FROM marketing_contacts c
                WHERE $where AND c.id>? ORDER BY c.id LIMIT 1000", [...$params, $last]);
            foreach ($rows as $row) {
                $last = (int)$row['id'];
                $eligible++;
                foreach (array_keys($fields) as $i) {
                    $point = $locations->address((string)$row['address_'.$i]);
                    if (!$point) continue;
                    $located++;
                    $miles = AudienceAiLocations::miles($plan['origin'], $point);
                    if ($plan['radius'] === null || $miles <= $plan['radius']) {
                        ++$inRange;
                        $byDistance = [$miles, $last];
                        $byGiving = [-(int)($row['lifetime'] ?? 0), $miles, $last];
                        $heap->insert(['id'=>$last,'location'=>$point[0],'miles'=>$miles,
                            'order'=>$distanceOrder ? $byDistance : $byGiving], $largest ? $byGiving : $byDistance);
                        if ($heap->count() > $plan['limit']) $heap->extract();
                    }
                    break;
                }
            }
        } while (count($rows) === 1000);
        // Sort the selected set before paging, independently of the cutoff criterion.
        $matches = iterator_to_array($heap, false);
        usort($matches, static fn($a, $b) => $a['order'] <=> $b['order']);
        return ['eligible'=>$eligible, 'located'=>$located, 'in_range'=>$inRange, 'matches'=>$matches];
    }

    /** Aggregate only the authorized page, after ranking. Resolve ties like Connection Briefing. */
    private function nearbyGiving(array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $totals = $this->store->all("SELECT /*+ MAX_EXECUTION_TIME(5000) */ contact_id, COUNT(*) gifts,
            SUM(cents) lifetime, MAX(cents) largest, MAX(CASE WHEN recency=1 THEN cents END) last_amount
            FROM (SELECT d.contact_id, CAST(d.amount*100 AS SIGNED) cents,
                ROW_NUMBER() OVER (PARTITION BY d.contact_id ORDER BY d.donated_at DESC,d.id DESC) recency
                FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
                WHERE c.audience_id=? AND c.deleted_at IS NULL AND c.is_archived=0 AND c.id IN ($marks)
            ) ranked GROUP BY contact_id", [$this->store->audienceId, ...$ids]);
        return array_column($totals, null, 'contact_id');
    }

    /** Live rows are resolved only for the signed-in owner of the stored query. */
    public function nearbyPage(array $plan, int $offset, int $size, string $role): array
    {
        if ($offset < 0 || $offset > 1000000) throw new InvalidArgumentException('Choose a valid results page.');
        $size = audiencePageSize(['per_page'=>$size], 'per_page', 100);
        return $this->store->transaction(function() use ($plan, $role, $offset, $size) {
            $matches = $this->nearest($plan, $role, null)['matches'];
            $total = count($matches);
            if ($offset >= $total) $offset = max(0, (int)ceil($total/$size)-1)*$size;
            $page = array_slice($matches, $offset, $size);
            $rows = [];
            if ($page) {
                $ids = array_column($page, 'id');
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $contacts = array_column($this->store->all("SELECT id, TRIM(CONCAT_WS(' ', first_name, last_name)) name, email
                    FROM marketing_contacts WHERE audience_id=? AND deleted_at IS NULL AND is_archived=0 AND id IN ($marks)",
                    [$this->store->audienceId, ...$ids]), null, 'id');
                $history = !empty($plan['history']) ? $this->nearbyGiving($ids) : [];
                foreach ($page as $match) {
                    $contact = $contacts[$match['id']];
                    $row = ['name'=>$contact['name'] ?: $contact['email'], 'email'=>$contact['email'],
                        'location'=>$match['location'], 'distance'=>ucfirst(self::nearbyMiles($match['miles']))];
                    if (!empty($plan['history'])) {
                        $gift = $history[$match['id']] ?? [];
                        $row['gifts'] = number_format((int)($gift['gifts'] ?? 0));
                        $row['lifetime'] = givingUsd((int)($gift['lifetime'] ?? 0));
                        foreach (['largest','last_amount'] as $key)
                            $row[$key] = givingUsd(isset($gift[$key]) ? (int)$gift[$key] : null);
                    }
                    $rows[] = $row;
                }
            }
            return compact('total', 'offset', 'rows');
        });
    }
}
