<?php
declare(strict_types=1);
require_once __DIR__.'/audience_flows.php';

trait AudienceFlows
{
    public function flowAvailable(): bool { return audienceFlowsInstalled($this->db); }
    public function flow(int $id,bool $lock=false,bool $removed=false): array
    {
        $r=$this->one('SELECT * FROM marketing_flows WHERE audience_id=? AND id=?'.($removed?'':' AND deleted_at IS NULL').($lock?' FOR UPDATE':''),[$this->audienceId,$id]);
        if(!$r)throw new InvalidArgumentException('This flow is unavailable in this audience.');
        $r['document']=audienceJson($r['draft_json']);$r['paused_nodes']=audienceJson($r['paused_nodes_json']);return $r;
    }
    public function flowLock(int $id,callable $operation): mixed
    {
        $key='mm-flow-'.$this->audienceId.'-'.$id;
        if((int)$this->one('SELECT GET_LOCK(?,10) acquired',[$key])['acquired']!==1)throw new InvalidArgumentException('This flow is busy. Try again.');
        try{return $operation();}finally{$this->one('SELECT RELEASE_LOCK(?)',[$key]);}
    }
    public function flowValidate(array $d,bool $activate=false): array
    {
        $catalog=$this->catalog();foreach(['entry','exit']as$key)audienceCompileRules($d[$key],$catalog);
        $errors=[];$trigger=$d['trigger'];$tagIds=array_map('intval',array_column($this->tags(true),'id'));$groupIds=[];foreach($this->groups(true)as$g)foreach($g['options']as$o)$groupIds[]=(int)$o['id'];
        $activeTagIds=array_map('intval',array_column($this->tags(),'id'));$activeGroupIds=[];foreach($this->groups()as$g)foreach($g['options']as$o)$activeGroupIds[]=(int)$o['id'];
        $validateTrigger=function(array $t)use(&$errors,$tagIds,$groupIds):void{
            if (isset(AUDIENCE_GIVING_TRIGGERS[$t['type']]) && ($problem=audienceGivingTriggerError($this,$t))) $errors[]=$problem;
            $id=(int)($t['id']??0);
            if(in_array($t['type'],['tag','untag'],true)&&!in_array($id,$tagIds,true))$errors[]='Choose an available trigger tag.';
            if(in_array($t['type'],['group','ungroup'],true)&&!in_array($id,$groupIds,true))$errors[]='Choose an available trigger group.';
            if($t['type']==='survey'&&$id&&!$this->one("SELECT id FROM marketing_collection_resources WHERE audience_id=? AND id=? AND kind='survey' AND deleted_at IS NULL",[$this->audienceId,$id]))$errors[]='Choose an available survey.';
            if($t['type']==='flow'&&(!$id||!$this->one('SELECT id FROM marketing_flows WHERE audience_id=? AND id=? AND deleted_at IS NULL',[$this->audienceId,$id])))$errors[]='Choose an available source flow.';
            if(in_array($t['type'],['open','click'],true)&&$id&&!$this->one('SELECT id FROM marketing_campaigns WHERE audience_id=? AND id=? AND deleted_at IS NULL',[$this->audienceId,$id]))$errors[]='Choose an available source email.';
            if(in_array($t['type'],['date','birthday'],true)){
                $field=$this->one('SELECT field_type FROM marketing_fields WHERE audience_id=? AND id=?',[$this->audienceId,(int)($t['field']??0)]);
                if(!$field||!in_array($field['field_type'],['date','birthday'],true))$errors[]='Choose a date or birthday audience field.';
            }
            if($t['type']==='profile'&&($t['field']??'')!==''&&!in_array($t['field'],['first_name','last_name','language','timezone',...array_map(static fn($f)=>(string)$f['id'],$this->fields())],true))$errors[]='Choose an available audience field.';
        };
        foreach([$trigger,...($d['additional_triggers']??[])]as$entryTrigger)$validateTrigger($entryTrigger);
        if(!$d['start']||!$d['nodes'])$errors[]='Add a first step.';
        $reachable=[];$map=array_column($d['nodes'],null,'id');$walk=function(string $id)use(&$walk,&$reachable,$map):void{if($id===''||isset($reachable[$id]))return;$reachable[$id]=true;$n=$map[$id];foreach(in_array($n['type'],['condition','split','wait'],true)?['yes','no']:['next']as$edge)$walk($n[$edge]);};$walk($d['start']);
        foreach($d['nodes']as$n){
            if(!isset($reachable[$n['id']]))$errors[]=$n['label'].': connect this step to the flow.';
            if(in_array($n['type'],['condition'],true))audienceCompileRules($n['rules'],$catalog);
            if($n['type']==='condition'&&empty($n['rules']['rules']))$errors[]=$n['label'].': add at least one condition.';
            if($n['type']==='tag'&&!in_array($n['tag_id'],$n['remove']?$tagIds:$activeTagIds,true))$errors[]=$n['label'].': choose an available tag.';
            if($n['type']==='group'&&!in_array($n['option_id'],$n['remove']?$groupIds:$activeGroupIds,true))$errors[]=$n['label'].': choose an available group.';
            if ($n['type']==='task') {
                if (!$this->one("SELECT id FROM users WHERE id=? AND account_status='active' AND role IN ('admin','editor')",[$n['assignee']??0])) $errors[]=$n['label'].': choose an active editor or administrator.';
                if (($n['due_days']??0)<0 || ($n['due_days']??0)>365) $errors[]='Choose a task deadline from 0 to 365 days.';
                if (strlen($n['label'])>255) $errors[]='Shorten the task title.';
            }
            if($n['type']==='split')$errors[]='Percentage testing is not available in MessageMonkey. Use audience conditions to choose a path.';
            if($n['type']==='until'&&!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$n['time']))$errors[]=$n['label'].': choose a time.';
            if($n['type']==='wait'){if(!isset($n['trigger']))$errors[]=$n['label'].': choose a trigger.';else $validateTrigger($n['trigger']);if($n['timeout']<60)$errors[]=$n['label'].': choose a timeout of at least one minute.';}
            if($n['type']==='update'){
                $field=$this->one('SELECT field_type FROM marketing_fields WHERE audience_id=? AND id=?',[$this->audienceId,(int)$n['field']]);
                if(!in_array($n['field'],['first_name','last_name','language','timezone'],true)&&!$field)$errors[]=$n['label'].': choose an editable audience field.';
                if($field){$definition=$this->one('SELECT * FROM marketing_fields WHERE audience_id=? AND id=?',[$this->audienceId,(int)$n['field']]);try{audienceFieldValue($definition,$n['value']);}catch(InvalidArgumentException $e){$errors[]=$n['label'].': '.$e->getMessage();}}
                if($n['field']==='timezone'&&$n['value']!==''&&!in_array($n['value'],DateTimeZone::listIdentifiers(),true))$errors[]='Choose a valid updated time zone.';
                if($n['field']==='language'&&$n['value']!==''&&!preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/D',$n['value']))$errors[]='Choose a valid updated language code.';
            }
            if($n['type']==='email'){
                try{$campaign=$this->campaign($n['campaign_id']);if(!in_array($campaign['campaign_type'],['regular','plain-text'],true)||!empty($campaign['draft']['experiment']))throw new InvalidArgumentException('Choose a regular or plain-text email.');$draft=$campaign['draft'];if(empty($draft['subject'])||empty($draft['from_name'])||empty($draft['from_email'])||empty($draft[$campaign['campaign_type']==='regular'?'design':'text']))throw new InvalidArgumentException('Complete the sender, subject and email content.');if(!empty($draft['design']))audienceGivingLinks($draft['design']);if($activate){$audience=$this->one('SELECT * FROM marketing_audiences WHERE id=?',[$this->audienceId]);$ready=$this->sendingReadiness($draft['from_email'],audienceJson($audience['settings_json']));if(!$ready['ready'])throw new InvalidArgumentException(implode(' ',$ready['reasons']));audienceDispatchBase(currentAccountPublicUrl());}}
                catch(InvalidArgumentException $e){$errors[]=$n['label'].': '.$e->getMessage();}
            }
        }
        return array_values(array_unique($errors));
    }
    public function saveFlow(string $name,array $raw,int $id=0,int $version=0): int
    {
        $name=trim(mb_substr($name,0,100));if($name==='')throw new InvalidArgumentException('Enter a flow name.');$d=audienceFlowDocument($raw);$this->flowValidate($d);
        $operation=function()use($name,$d,$id,$version):int{return $this->transaction(function()use($name,$d,$id,$version):int{
            if($id){$row=$this->flow($id,true);if((int)$row['version']!==$version)throw new InvalidArgumentException('This flow changed. Reload before saving. Your draft is still available.');if($row['state']==='running')throw new InvalidArgumentException('Pause this flow before editing.');$this->write('UPDATE marketing_flows SET name=?,draft_json=?,version=version+1 WHERE id=? AND audience_id=?',[$name,json_encode($d,JSON_THROW_ON_ERROR),$id,$this->audienceId]);return $id;}
            $this->write('INSERT INTO marketing_flows(audience_id,name,draft_json,cursor_json,paused_nodes_json) VALUES (?,?,?,JSON_OBJECT(),JSON_ARRAY())',[$this->audienceId,$name,json_encode($d,JSON_THROW_ON_ERROR)]);return (int)$this->db->insert_id;
        });};return $id?$this->flowLock($id,$operation):$operation();
    }
    public function flowOperation(int $id,int $version,string $op,string $node='',string $name=''): int
    {
        return $this->flowLock($id,function()use($id,$version,$op,$node,$name):int{return $this->transaction(function()use($id,$version,$op,$node,$name):int{
            $row=$this->flow($id,true,in_array($op,['restore','delete'],true));if((int)$row['version']!==$version)throw new InvalidArgumentException('This flow changed. Reload before trying again.');
            if(in_array($op,['restore','delete'],true)&&!$row['deleted_at'])throw new InvalidArgumentException('Only archived flows can be restored or permanently deleted.');
            if($op==='rename'){
                $name=audienceText(['name'=>$name],'name',100);
                if($name==='')throw new InvalidArgumentException('Enter a flow name.');
                if($name!==$row['name']){
                    $this->write('UPDATE marketing_flows SET name=?,version=version+1 WHERE audience_id=? AND id=?',[$name,$this->audienceId,$id]);
                }
                return $id;
            }
            if($op==='replicate')return $this->saveFlow(mb_substr($row['name'].' (copy)',0,100),$row['document']);
            if($op==='activate'){
                if(function_exists('isRestrictedDemoSession')&&isRestrictedDemoSession()||function_exists('accountSecurityAccessAllowed')&&!accountSecurityAccessAllowed())throw new InvalidArgumentException('Starting a flow requires an unrestricted editor or administrator.');
                if($row['state']==='running')throw new InvalidArgumentException('This flow is already active.');
                foreach([$row['document']['trigger'],...($row['document']['additional_triggers']??[])]as$entryTrigger)if(($entryTrigger['type']??'')==='flow'&&(int)($entryTrigger['id']??0)===$id)throw new InvalidArgumentException('A flow cannot trigger itself.');
                $d=audienceFlowDocument($row['document']);$errors=$this->flowValidate($d,true);if($errors)throw new InvalidArgumentException(implode(' ',$errors));
                if (in_array('task',array_column($d['nodes'],'type'),true)) {
                    if (!$this->one("SELECT id FROM users WHERE id=? AND account_status='active' AND role IN ('admin','editor')",[$this->actorId])) throw new InvalidArgumentException('An active editor or administrator must activate a task step.');
                    $d['task_creator']=$this->actorId;
                }
                // Snapshot designs and sender binding once. Later draft changes cannot change an enrolled person's path.
                $d['email_snapshots']=[];$audience=$this->one('SELECT * FROM marketing_audiences WHERE id=?',[$this->audienceId]);
                foreach($d['nodes']as$n)if($n['type']==='email'){
                    $campaign=$this->campaign($n['campaign_id']);$draft=$campaign['draft'];$draft['send_time']=['mode'=>'now'];$draft['resend']=['enabled'=>false];unset($draft['experiment']);
                    $links=[];foreach($this->all("SELECT public_key,kind FROM marketing_collection_resources WHERE audience_id=? AND state='published' AND deleted_at IS NULL AND kind IN ('survey','preferences')",[$this->audienceId])as$r)$links[$r['public_key']]=$r['kind'];
                    $d['email_snapshots'][$n['id']]=['reply_to'=>$this->inboxCampaignReplyTo($draft),'draft'=>$draft,'type'=>$campaign['campaign_type'],'identity'=>$this->designRecipientContext(0,$audience),'ses'=>audienceSesBinding($this->sesSettings()),'base'=>audienceDispatchBase(currentAccountPublicUrl()),'collection_links'=>$links,'campaign_id'=>$n['campaign_id'],'campaign_version'=>(int)$campaign['version']];
                }
                $encoded=json_encode($d,JSON_THROW_ON_ERROR);$old=$row['published_revision']?$this->one('SELECT document_json FROM marketing_flow_revisions WHERE audience_id=? AND flow_id=? AND id=?',[$this->audienceId,$id,$row['published_revision']]):null;
                if(!$old||audienceJson($old['document_json'])!=$d){$this->write('INSERT INTO marketing_flow_revisions(audience_id,flow_id,document_json,actor_label) VALUES (?,?,?,?)',[$this->audienceId,$id,$encoded,$this->actorLabel]);$revision=(int)$this->db->insert_id;}else $revision=(int)$row['published_revision'];
                $cursor=audienceJson($row['cursor_json']);if(!$row['published_revision'])$cursor=$this->flowCursor();
                // Activation or resume starts fresh. Never replay a paused interval.
                unset($cursor['date_windows'],$cursor['giving_after']);
                if (array_intersect_key(AUDIENCE_GIVING_TRIGGERS,array_flip(array_column([$d['trigger'],...$d['additional_triggers']],'type')))) {
                    $start=$this->one('SELECT UTC_TIMESTAMP(6) AS at_utc,COALESCE(MAX(e.id),0) last_id FROM marketing_contact_events e JOIN marketing_contacts c ON c.id=e.contact_id WHERE c.audience_id=?',[$this->audienceId]);
                    $cursor['giving_after']=['at'=>$start['at_utc'],'contact'=>(int)$start['last_id']];
                }
                if(in_array('complaint',array_column([$d['trigger'],...$d['additional_triggers']],'type'),true)){
                    // Skip complaints recorded before activation without advancing other triggers' cursors.
                    $start=$row['published_revision']?$this->flowCursor():$cursor;
                    $cursor['complaint_after']=['contact'=>$start['contact'],'message'=>$start['message']];
                }
                $this->write("UPDATE marketing_flows SET state='running',published_revision=?,cursor_json=?,version=version+1 WHERE id=? AND audience_id=?",[$revision,json_encode($cursor,JSON_THROW_ON_ERROR),$id,$this->audienceId]);
            }elseif($op==='pause')$this->write("UPDATE marketing_flows SET state='paused',version=version+1 WHERE audience_id=? AND id=?",[$this->audienceId,$id]);
            elseif(in_array($op,['pause_node','resume_node'],true)){
                if(!in_array($node,array_column($row['document']['nodes'],'id'),true))throw new InvalidArgumentException('Choose an available step.');$nodes=$row['paused_nodes'];$nodes=$op==='pause_node'?array_values(array_unique([...$nodes,$node])):array_values(array_diff($nodes,[$node]));$this->write('UPDATE marketing_flows SET paused_nodes_json=?,version=version+1 WHERE audience_id=? AND id=?',[json_encode($nodes,JSON_THROW_ON_ERROR),$this->audienceId,$id]);
            }elseif(in_array($op,['archive','remove'],true)){
                $this->write("UPDATE marketing_flows SET state='paused',deleted_at=UTC_TIMESTAMP(),version=version+1 WHERE audience_id=? AND id=?",[$this->audienceId,$id]);
                $this->write("UPDATE marketing_flow_runs SET state='exited',ended_at=UTC_TIMESTAMP(),error_message='Flow removed' WHERE audience_id=? AND flow_id=? AND state IN ('active','failed')",[$this->audienceId,$id]);
                $this->write("UPDATE marketing_campaign_deliveries d JOIN marketing_flow_runs r ON r.id=d.flow_run_id AND r.audience_id=d.audience_id SET d.state='cancelled',d.version=d.version+1 WHERE r.audience_id=? AND r.flow_id=? AND d.state IN ('scheduled','sending','paused')",[$this->audienceId,$id]);
                $this->write("UPDATE marketing_campaign_recipients p JOIN marketing_campaign_deliveries d ON d.id=p.delivery_id AND d.audience_id=p.audience_id JOIN marketing_flow_runs r ON r.id=d.flow_run_id AND r.audience_id=d.audience_id SET p.state='cancelled' WHERE r.audience_id=? AND r.flow_id=? AND p.state='queued'",[$this->audienceId,$id]);
            }elseif($op==='restore')$this->write("UPDATE marketing_flows SET state='draft',deleted_at=NULL,published_revision=NULL,cursor_json=JSON_OBJECT(),paused_nodes_json=JSON_ARRAY(),version=version+1 WHERE audience_id=? AND id=?",[$this->audienceId,$id]);
            elseif($op==='delete'){
                if($this->one("SELECT p.id FROM marketing_campaign_recipients p JOIN marketing_campaign_deliveries d ON d.id=p.delivery_id AND d.audience_id=p.audience_id JOIN marketing_flow_runs r ON r.id=d.flow_run_id AND r.audience_id=d.audience_id WHERE r.audience_id=? AND r.flow_id=? AND p.state='processing' LIMIT 1",[$this->audienceId,$id]))throw new InvalidArgumentException('Wait for processing email receipts to finish before deleting this flow.');
                // Delivery snapshots and recipient tokens remain valid for sent mail and opt-outs.
                $this->write("UPDATE marketing_campaign_recipients p JOIN marketing_campaign_deliveries d ON d.id=p.delivery_id AND d.audience_id=p.audience_id JOIN marketing_flow_runs r ON r.id=d.flow_run_id AND r.audience_id=d.audience_id SET p.state='cancelled' WHERE r.audience_id=? AND r.flow_id=? AND p.state='queued'",[$this->audienceId,$id]);
                $this->write("UPDATE marketing_campaign_deliveries d JOIN marketing_flow_runs r ON r.id=d.flow_run_id AND r.audience_id=d.audience_id SET d.state='cancelled',d.version=d.version+1 WHERE r.audience_id=? AND r.flow_id=? AND d.state IN ('scheduled','sending','paused')",[$this->audienceId,$id]);
                $this->write('DELETE s FROM marketing_flow_steps s JOIN marketing_flow_runs r ON r.id=s.run_id AND r.audience_id=s.audience_id WHERE r.audience_id=? AND r.flow_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_flow_runs WHERE audience_id=? AND flow_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_flow_revisions WHERE audience_id=? AND flow_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_flows WHERE audience_id=? AND id=?',[$this->audienceId,$id]);
            }
            else throw new InvalidArgumentException('Choose a supported flow action.');
            return $id;
        });});
    }
    public function flowCursor(): array
    {
        return ['contact'=>(int)$this->one('SELECT COALESCE(MAX(e.id),0) n FROM marketing_contact_events e JOIN marketing_contacts c ON c.id=e.contact_id WHERE c.audience_id=?',[$this->audienceId])['n'],
            'message'=>(int)$this->one('SELECT COALESCE(MAX(id),0) n FROM marketing_message_events WHERE audience_id=?',[$this->audienceId])['n'],
            'survey'=>(int)$this->one('SELECT COALESCE(MAX(id),0) n FROM marketing_collection_responses WHERE audience_id=?',[$this->audienceId])['n'],'date'=>0];
    }
    public function flowMatches(int $person,array $rules): bool
    {
        [$where,$params]=$this->where(audienceListFilters(['archived'=>'all']),$rules);
        return (bool)$this->one('SELECT c.id FROM marketing_contacts c WHERE '.$where.' AND c.id=?',[...$params,$person]);
    }
    /** Read outcomes for the visible flows together, including every terminal state. */
    public function flowRunTotals(array $ids): array
    {
        if (!$ids) return [];
        $totals = [];
        foreach ($ids as $id) $totals[(int) $id] = ['started'=>0] + array_fill_keys(array_keys(AUDIENCE_FLOW_RUN_LABELS), 0);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $outcome = audienceFlowRunOutcomeSql();
        $rows = $this->all("SELECT r.flow_id,$outcome outcome,COUNT(*) n
            FROM marketing_flow_runs r WHERE r.audience_id=? AND r.flow_id IN ($placeholders)
            GROUP BY r.flow_id,$outcome", [$this->audienceId, ...$ids]);
        foreach ($rows as $row) {
            $totals[(int) $row['flow_id']][$row['outcome']] = (int) $row['n'];
            $totals[(int) $row['flow_id']]['started'] += (int) $row['n'];
        }
        return $totals;
    }

    /** One consistent export, independent of screen pagination and concurrent enrolment. */
    public function flowExportRuns(int $id,array $input=[]): Generator
    {
        $node=audienceText($input,'node',40);$state=audienceText($input,'state',20);
        $where='r.audience_id=? AND r.flow_id=?';$params=[$this->audienceId,$id];
        if(isset(AUDIENCE_FLOW_RUN_LABELS[$state])){$where.=' AND ('.audienceFlowRunOutcomeSql().')=?';$params[]=$state;}
        if($node!==''){$where.=' AND EXISTS(SELECT 1 FROM marketing_flow_steps s WHERE s.run_id=r.id AND s.audience_id=r.audience_id AND s.node_key=?)';$params[]=$node;}
        $this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        try{
            $this->flow($id,false,true);
            $last=(string)($this->one('SELECT MAX(r.id) last_id FROM marketing_flow_runs r WHERE '.$where,$params)['last_id']??'0');
            $first=true;
            do{
                $comparison=$first?'<=':'<';$first=false;
                $batch=$this->all('SELECT r.id,r.state,r.error_message,r.node_key,r.started_at,r.ended_at,c.email,c.deleted_at
                    FROM marketing_flow_runs r JOIN marketing_contacts c ON c.id=r.contact_id AND c.audience_id=r.audience_id
                    WHERE '.$where.' AND r.id'.$comparison.'? ORDER BY r.id DESC LIMIT 200',[...$params,$last]);
                foreach($batch as$row){$last=(string)$row['id'];yield $row;}
            }while(count($batch)===200);
        }finally{$this->db->rollback();}
    }

    public function flowNodeCounts(int $id): array
    {
        return $this->all('SELECT s.node_key,s.state,COUNT(*) n
            FROM marketing_flow_steps s JOIN marketing_flow_runs r ON r.id=s.run_id AND r.audience_id=s.audience_id
            WHERE r.audience_id=? AND r.flow_id=? GROUP BY s.node_key,s.state', [$this->audienceId, $id]);
    }

    public function flowReport(int $id,array $input=[]): array
    {
        $size=audiencePageSize($input);$this->flow($id,false,true);$node=audienceText($input,'node',40);$state=audienceText($input,'state',20);$page=max(1,(int)($input['page']??1));
        $where='r.audience_id=? AND r.flow_id=?';$params=[$this->audienceId,$id];
        if(isset(AUDIENCE_FLOW_RUN_LABELS[$state])){$where.=' AND ('.audienceFlowRunOutcomeSql().')=?';$params[]=$state;}
        if($node!==''){$where.=' AND EXISTS(SELECT 1 FROM marketing_flow_steps s WHERE s.run_id=r.id AND s.node_key=?)';$params[]=$node;}
        $total=(int)$this->one('SELECT COUNT(*) n FROM marketing_flow_runs r WHERE '.$where,$params)['n'];$page=min($page,max(1,(int)ceil($total/$size)));
        $runs=$this->all('SELECT r.*,c.email,c.first_name,c.last_name,c.deleted_at FROM marketing_flow_runs r JOIN marketing_contacts c ON c.id=r.contact_id WHERE '.$where.' ORDER BY r.id DESC LIMIT ? OFFSET ?',[...$params,$size,($page-1)*$size]);
        if ($runs) {
            $runIds = array_column($runs, 'id');
            $placeholders = implode(',', array_fill(0, count($runIds), '?'));
            $steps = $this->all("SELECT run_id,node_key,state,result_json,created_at,completed_at
                FROM marketing_flow_steps WHERE audience_id=? AND run_id IN ($placeholders) ORDER BY run_id,id",
                [$this->audienceId, ...$runIds]);
            $stepsByRun = [];
            foreach ($steps as $step) {
                $runId = $step['run_id'];
                unset($step['run_id']);
                $stepsByRun[$runId][] = $step;
            }
            foreach ($runs as &$run) $run['steps'] = $stepsByRun[$run['id']] ?? [];
            unset($run);
        }
        $counts = $this->flowRunTotals([$id])[$id];
        $totals = [];
        foreach (array_keys(AUDIENCE_FLOW_RUN_LABELS) as $outcome) $totals[] = ['state'=>$outcome, 'n'=>$counts[$outcome]];
        return ['totals'=>$totals,
            'nodes'=>$this->flowNodeCounts($id),'runs'=>$runs,'total'=>$total,'page'=>$page,'per_page'=>$size,'pages'=>max(1,(int)ceil($total/$size))];
    }
}
