<?php
$definitionStatus = ($_GET['definition_status']??'active')==='archived'?'archived':'active';
$search = audienceText($_GET,'list_search');
$definitionStatusCounts=['active'=>0,'archived'=>0];
foreach($segments as$definition)if($search===''||mb_stripos($definition['name'],$search)!==false)++$definitionStatusCounts[empty($definition['archived_at'])?'active':'archived'];
$segmentRows = array_values(array_filter($segments,fn($s)=>($definitionStatus==='archived'?!empty($s['archived_at']):empty($s['archived_at']))&&($search===''||mb_stripos($s['name'],$search)!==false)));
$segmentOrders = [
    'name'=>['name','asc','Name (A–Z)'],
    'name_desc'=>['name','desc','Name (Z–A)'],
    'connections_asc'=>['active','asc','Active Connections (Low to High)'],
    'connections_desc'=>['active','desc','Active Connections (High to Low)'],
    'archived_asc'=>['archived','asc','Archived Connections (Low to High)'],
    'archived_desc'=>['archived','desc','Archived Connections (High to Low)'],
    'newest'=>['created_at','desc','Date Created (Newest)'],
    'oldest'=>['created_at','asc','Date Created (Oldest)'],
    'modified_newest'=>['updated_at','desc','Date Modified (Newest)'],
    'modified_oldest'=>['updated_at','asc','Date Modified (Oldest)'],
];
$segmentOrder = $_GET['segment_order']??null;
if (!is_string($segmentOrder)||!isset($segmentOrders[$segmentOrder])) {
    $descending = ($_GET['segment_direction']??'asc')==='desc';
    $segmentOrder = ($_GET['segment_sort']??'name')==='created_at'
        ? ($descending?'newest':'oldest')
        : ($descending?'name_desc':'name');
}
[$segmentSort,$segmentDirection] = $segmentOrders[$segmentOrder];
$sortMultiplier = $segmentDirection==='desc'?-1:1;
if (in_array($segmentSort,['active','archived'],true)) {
    if (!isset($segmentCounts)) {
        $segmentCounts = [];
        foreach (array_chunk($segmentRows,100) as $batch) {
            $segmentCounts += $store->segmentConnectionCounts($batch,$catalog,$tags);
        }
    }
    usort($segmentRows,static fn($a,$b)=>$sortMultiplier*(($segmentCounts[$a['id']][$segmentSort]??0)<=>($segmentCounts[$b['id']][$segmentSort]??0))?:strnatcasecmp($a['name'],$b['name']));
} else {
    usort($segmentRows,static fn($a,$b)=>$sortMultiplier*strnatcasecmp($a[$segmentSort]??'',$b[$segmentSort]??''));
}
$segmentSize = audiencePageSize($_GET,'segment_size',100);
$segmentPage = max(1,min((int)($_GET['segment_page']??1),(int)ceil(count($segmentRows)/$segmentSize)));
$visibleSegments = array_slice($segmentRows,($segmentPage-1)*$segmentSize,$segmentSize);
$segmentCounts ??= $store->segmentConnectionCounts($visibleSegments,$catalog,$tags);
$segmentHeaderParams = ['view'=>'segments','definition_status'=>$definitionStatus,'list_search'=>$search,'segment_size'=>$segmentSize];

