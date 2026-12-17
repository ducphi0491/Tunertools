<?php
declare(strict_types=1);
$androidApiStarted = hrtime(true);
require __DIR__ . '/common.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
const ANDROID_VERSION = '1.7.1';
// Additive protocol: do not change legacy API, queue or arrangement versions.
const ANDROID_AI_MODELS = ['small','medium'];
const ANDROID_MODEL_SELECTION_VERSION = 1;
const ANDROID_MODES = ['easy','balanced','original'];
const ANDROID_ARRANGEMENT_VERSION = '1.9.2';
const ANDROID_DEFAULT_MODE = 'balanced';
// Legacy clients (including Chord AI) retain their original one-slot pool.
// TAB queue v1 uses an independent, random installation secret over HTTPS.
// Keep client_hash unchanged for the existing local AI/Chord cancellation protocol.
const ANDROID_TEST_OWNER = 'android-test-v171';
const ANDROID_MAX_AUDIO = 104857600;
const ANDROID_MAX_GP = 52428800;
const ANDROID_AI_INSTRUMENTS = ['acoustic_piano','electric_piano','chromatic_percussion','organ','acoustic_guitar','clean_electric_guitar','distorted_electric_guitar','acoustic_bass','electric_bass','violin','viola','cello','contrabass','orchestral_harp','timpani','string_ensemble','synth_strings','voice','orchestra_hit','trumpet','trombone','tuba','french_horn','brass_section','soprano_and_alto_sax','tenor_sax','baritone_sax','oboe','english_horn','bassoon','clarinet','flutes','synth_lead','synth_pad'];
const ANDROID_AI_GUITARS = ['acoustic_guitar','clean_electric_guitar','distorted_electric_guitar'];
// Accept individual video URLs only. Canonicalize and strip share/tracking query data.
// This validates syntax, not video availability or the worker's download capability.
function android_video_link($raw): ?array {
    if (!is_string($raw)) return null;
    $raw=trim($raw);
    if ($raw==='' || strlen($raw)>4096 || preg_match('~[\x00-\x20\x7f]~',$raw) || str_contains($raw,chr(92))) return null;
    $candidate=str_contains($raw,'://')?$raw:'https://'.$raw;
    $p=parse_url($candidate);
    if (!is_array($p) || !in_array(strtolower($p['scheme']??''),['http','https'],true) || isset($p['user']) || isset($p['pass']) || (isset($p['port'])&&!in_array($p['port'],[80,443],true))) return null;
    $host=strtolower($p['host']??''); $path=$p['path']??'';
    $queryValue=static function(string $name) use ($p): ?string {
        $values=[];
        foreach(explode('&',$p['query']??'') as $part) {
            $kv=explode('=',$part,2);
            if($kv[0]===$name) $values[]=$kv[1]??null;
        }
        return count($values)===1?$values[0]:null;
    };
    $link=static fn(string $provider,string $url): array=>['provider'=>$provider,'url'=>$url];
    if(in_array($host,['youtube.com','www.youtube.com','m.youtube.com','music.youtube.com','youtu.be'],true)) {
        $id=null;
        if($host==='youtu.be') { if(preg_match('~\A/([A-Za-z0-9_-]{11})/?\z~D',$path,$m)) $id=$m[1]; }
        elseif(in_array($path,['/watch','/watch/'],true)) $id=$queryValue('v');
        elseif(preg_match('~\A/(?:shorts|live|embed)/([A-Za-z0-9_-]{11})/?\z~D',$path,$m)) $id=$m[1];
        return is_string($id)&&preg_match('~\A[A-Za-z0-9_-]{11}\z~D',$id)?$link('youtube','https://www.youtube.com/watch?v='.$id):null;
    }
    if(in_array($host,['tiktok.com','www.tiktok.com','m.tiktok.com'],true)) {
        if(preg_match('~\A/(@[A-Za-z0-9_.-]+/video/[0-9]{1,24}|t/[A-Za-z0-9_-]{1,128})/?\z~D',$path,$m)) return $link('tiktok','https://www.tiktok.com/'.$m[1].'/');
        return null;
    }
    if(in_array($host,['vm.tiktok.com','vt.tiktok.com'],true)) {
        return preg_match('~\A/([A-Za-z0-9_-]{1,128})/?\z~D',$path,$m)?$link('tiktok','https://'.$host.'/'.$m[1].'/'):null;
    }
    if(in_array($host,['facebook.com','www.facebook.com','m.facebook.com','web.facebook.com','fb.com','www.fb.com'],true)) {
        $id=null;
        if(in_array($path,['/watch','/watch/','/video.php','/video/video.php'],true)) $id=$queryValue('v');
        elseif(preg_match('~\A/(?:reel|reels)/([0-9]{1,24})/?\z~D',$path,$m)) return $link('facebook','https://www.facebook.com/reel/'.$m[1].'/');
        elseif(preg_match('~\A/(?:[A-Za-z0-9_.-]+/)?videos/(?:[A-Za-z0-9_.-]+/)?([0-9]{1,24})/?\z~D',$path,$m)) $id=$m[1];
        if(is_string($id)&&preg_match('~\A[0-9]{1,24}\z~D',$id)) return $link('facebook','https://www.facebook.com/watch/?v='.$id);
        if(preg_match('~\A/(share/(?:r/|v/)?[A-Za-z0-9_-]{1,128})/?\z~D',$path,$m)) return $link('facebook','https://www.facebook.com/'.$m[1].'/');
        return null;
    }
    if($host==='fb.watch') return preg_match('~\A/([A-Za-z0-9_-]{1,128})/?\z~D',$path,$m)?$link('facebook','https://fb.watch/'.$m[1].'/'):null;
    return null;
}

function android_ai_instruments($raw): array {
    if (!is_array($raw) || count($raw)>count(ANDROID_AI_INSTRUMENTS)) api_error('Invalid instruments.',400,'invalid_instruments');
    foreach ($raw as $name) if(!is_string($name)||!in_array($name,ANDROID_AI_INSTRUMENTS,true)) api_error('Invalid instruments.',400,'invalid_instruments');
    $list=array_values(array_unique($raw)); sort($list,SORT_STRING); return $list;
}
function android_ai_native(array $list): bool { return count(array_diff($list,ANDROID_AI_GUITARS))>0; }
function android_ai_ready(array $config, $hb): bool {
    return ($hb['instrument_selection_version']??0)===1 &&
        rtrim((string)($config['muscriptorBaseUrl']??''),'/')==='http://127.0.0.1:8222' &&
        is_file(app_root().'/server/android-score-export.mjs');
}

// A missing field is the old wire protocol: keep the original Small pipeline.
function android_model_requested(array $post,string $rid): ?string {
    if(!array_key_exists('ai_model',$post)) return null;
    $model=$post['ai_model'];
    if(!is_string($model)||!in_array($model,ANDROID_AI_MODELS,true)) api_error('Invalid AI model.',400,'invalid_ai_model');
    if(!tt_tab_request_id($rid)) api_error('AI model selection is available for TAB jobs only.',400,'model_tab_only');
    return $model;
}
function android_model_saved(array $req): string {
    $model=$req['ai_model']??'small';
    if(!is_string($model)||!in_array($model,ANDROID_AI_MODELS,true)) api_error('Invalid saved AI model.',409,'invalid_saved_ai_model');
    return $model;
}
function android_model_available(array $config,$hb): array {
    if(!is_array($hb)||($hb['model_selection_version']??0)!==ANDROID_MODEL_SELECTION_VERSION||
        empty($hb['model_selection_local_ready'])||($hb['version']??'')!==ANDROID_VERSION||
        ($hb['worker_build']??'')!==ANDROID_ARRANGEMENT_VERSION||empty($hb['android_variants'])||
        !android_queue_worker_ready($hb)||!tt_tab_ready($config,$hb)) return [];
    $models=$hb['available_models']??[];
    if(!is_array($models)||count($models)!==2||!in_array('small',$models,true)||!in_array('medium',$models,true)) return [];
    return ANDROID_AI_MODELS;
}
function android_model_result_verified(array $req,array $status): bool {
    // Legacy jobs never needed an attestation; all explicit model jobs do.
    if(!array_key_exists('ai_model',$req)) return true;
    return is_string($req['ai_model'])&&in_array($req['ai_model'],ANDROID_AI_MODELS,true)&&
        ($status['ai_model_used']??null)===$req['ai_model'];
}
function android_model_require_result(array $req,array $status): void {
    if(!android_model_result_verified($req,$status)) api_error('AI model result could not be verified. Please analyse again.',409,'model_result_unverified');
}

function android_mode_revision_ok(array $req,string $mode): bool {
    $v=(string)($req['arrangement_version']??'');
    return $v===ANDROID_ARRANGEMENT_VERSION || ($mode!=='easy' && $v==='1.9.1');
}
function android_config(): array {
    return read_json_file(app_root().'/config/android_tab.json') ?? [];
}
function android_queue_owner(): string {
    if (!array_key_exists('HTTP_X_TUNER_TAB_TOKEN',$_SERVER)) return ANDROID_TEST_OWNER;
    $token=$_SERVER['HTTP_X_TUNER_TAB_TOKEN'];
    if(!is_string($token)||!preg_match('/\A[a-f0-9]{64}\z/D',$token)) api_error('Invalid TAB installation token.',401,'invalid_tab_token');
    return 'android-v2-'.hash('sha256',$token);
}
function android_effective_owner(array $row): string {
    $legacy=(string)($row['client_hash']??'');
    if($legacy!==ANDROID_TEST_OWNER) return $legacy;
    $hash=$row['tab_owner_hash']??null;
    if($hash===null) return ANDROID_TEST_OWNER;
    return is_string($hash)&&preg_match('/\Aandroid-v2-[a-f0-9]{64}\z/D',$hash)?$hash:'';
}
function android_owner_matches(array $row,string $owner,bool $allowLegacy=false): bool {
    $actual=android_effective_owner($row);
    return $actual!=='' && (hash_equals($actual,$owner) || ($allowLegacy && $actual===ANDROID_TEST_OWNER));
}
function android_store_owner(string $owner): ?string { return $owner===ANDROID_TEST_OWNER?null:$owner; }
function android_queue_worker_ready($hb): bool {
    return ($hb['multi_user_queue_version']??0)===1 && time()-(int)($hb['updated_at_unix']??0)<=30;
}
function android_queue_assert_worker(string $owner,$hb): void {
    if($owner!==ANDROID_TEST_OWNER && !android_queue_worker_ready($hb)) api_error('Update TAB queue worker first or wait for heartbeat.',503,'queue_worker_not_ready');
}
function android_queue_capacity(array $config): int { return max(1,min(10,(int)($config['maxQueuedJobs']??3))); }
function android_active_jobs(array $jobs): array {
    return array_values(array_filter($jobs,static fn($j)=>in_array($j['state'],['queued','running'],true)));
}
function android_queue_admit(array $active,string $owner): void {
    foreach($active as $j) if(android_owner_matches($j,$owner)) {
        if($owner===ANDROID_TEST_OWNER) api_error('Dang co mot job Android test. Hay thu lai sau.',409,'test_job_active');
        api_error('Thiet bi da co mot yeu cau dang cho hoac xu ly.',409,'client_job_active');
    }
}
// All Android admissions are serialized by queue.lock. Monotonic order resolves
// multiple requests committed within the same second/millisecond.
function android_next_queue_order(array $jobs): int {
    $next=(int)floor(microtime(true)*1000);
    foreach($jobs as $job) $next=max($next,(int)($job['queue_order']??0)+1);
    return $next;
}
function android_queue_median(array $samples): ?int {
    if(count($samples)<3) return null;
    sort($samples,SORT_NUMERIC); $n=count($samples); $mid=intdiv($n,2);
    return $n%2===1?(int)$samples[$mid]:(int)round(($samples[$mid-1]+$samples[$mid])/2);
}
function android_queue_details(array $config,string $id): array {
    $jobs=list_job_summaries($config,true); $active=android_active_jobs($jobs);
    $queued=array_values(array_filter($active,static fn($j)=>$j['state']==='queued'));
    $running=array_values(array_filter($active,static fn($j)=>$j['state']==='running'));
    usort($queued,static fn($a,$b)=>($a['queue_order']<=>$b['queue_order'])?:strcmp($a['job_id'],$b['job_id']));
    $position=null; $ahead=[];
    foreach($queued as $i=>$j) { if($j['job_id']===$id) { $position=$i+1; break; } $ahead[]=$j; }
    // A concurrent transition may remove this job from the queue. The next poll
    // will report its new stage; never fabricate a queue position in that race.
    if($position===null) return [];
    $out=['queue_position'=>$position,'queue_ahead'=>count($running)+count($ahead),
        'queue_capacity'=>android_queue_capacity($config),'queue_wait_ms'=>null,'queue_estimate_method'=>'none'];
    // Estimate only from recent, measured processing durations, excluding time queued.
    // Different audio lengths can still vary substantially; this is not a deadline.
    $history=array_values(array_filter($jobs,static fn($j)=>$j['state']==='done'&&is_int($j['processing_ms']??null)&&$j['updated_at_unix']>=time()-86400));
    usort($history,static fn($a,$b)=>$b['updated_at_unix']<=>$a['updated_at_unix']);
    $samples=['analysis'=>[],'variant'=>[]];
    foreach($history as $j) if(count($samples[$j['queue_kind']])<20) $samples[$j['queue_kind']][]=$j['processing_ms'];
    $ms=0; $now=(int)floor(microtime(true)*1000);
    foreach($running as $j) {
        $started=$j['processing_started_ms'];
        if(!is_int($started)||$started>$now) return $out;
        $elapsed=$now-$started;
        $remaining=array_map(static fn($v)=>$v-$elapsed,array_values(array_filter($samples[$j['queue_kind']],static fn($v)=>$v>$elapsed)));
        $estimate=android_queue_median($remaining); if($estimate===null) return $out; $ms+=$estimate;
    }
    foreach($ahead as $j) { $estimate=android_queue_median($samples[$j['queue_kind']]); if($estimate===null) return $out; $ms+=$estimate; }
    if($ms<=43200000) { $out['queue_wait_ms']=$ms; $out['queue_estimate_method']='recent_median'; }
    return $out;
}
function android_queue_lock(string $root) {
    $lock=@fopen($root.DIRECTORY_SEPARATOR.'queue.lock','c+b');
    if(!$lock || !flock($lock,LOCK_EX)) api_error('Khong khoa duoc hang doi.',503,'queue_lock');
    return $lock; // release on request shutdown
}
function android_title(string $title): string {
    $title=preg_replace('~[\p{C}\\\\/:*?"<>|]+~u','_', $title) ?: 'Ban_nhac';
    $title=trim($title," .\t\r\n");
    // Bound UTF-8 by codepoints without mbstring dependency.
    if(preg_match('/\A.{1,90}/us',$title,$m)) $title=$m[0];
    return $title!=='' ? $title : 'Ban_nhac';
}
function android_job(array $config,string $owner,string $job): array {
    $dir=job_dir($config,$job);
    $req=read_json_file($dir.'/request.json');
    if(!is_array($req)||($req['client_kind']??'')!=='android'||!android_owner_matches($req,$owner,true)) api_error('Khong tim thay job hoac job da het han.',404,'job_not_found');
    $status=read_json_file($dir.'/status.json');
    if(!is_array($status)) api_error('Trang thai job dang cap nhat.',503,'status_retry');
    return [$dir,$status];
}
function android_result(string $dir,array $status,string $id): array {
    android_model_require_result(read_json_file($dir.'/request.json')??[],$status);
    $path=$dir.'/result.gp';
    $size=is_file($path)?filesize($path):false;
    if(!$size || $size>ANDROID_MAX_GP) api_error('File GP chua san sang hoac da het han.',404,'result_missing');
    $sha=hash_file('sha256',$path);
    if($sha===false) api_error('Khong doc duoc file GP.',500,'result_read');
    return ['file_name'=>android_title((string)($status['metadata']['title']??'Ban_nhac')).'.gp',
        'download_url'=>'?action=download&job='.$id,'size_bytes'=>$size,'sha256'=>$sha];
}
function android_new_timing(): array {
    $ms=(int)round(microtime(true)*1000);
    return ['version'=>'1.9.5','created_ms'=>$ms,'stage_started_ms'=>$ms,'stage'=>'queued','attempt'=>0,'steps'=>[]];
}
function android_timing(array $status): array {
    $t=$status['timing']??null;
    if(!is_array($t)||($t['version']??'')!=='1.9.5'||($t['stage']??'')!==($status['stage']??'')) return ['available'=>false];
    if(in_array($status['state']??'', ['done','error','cancelled'],true)&&!isset($t['finished_ms'])) return ['available'=>false];
    $start=(int)($t['created_ms']??0); $stageStart=(int)($t['stage_started_ms']??0);
    $end=(int)($t['finished_ms']??round(microtime(true)*1000));
    if($start<1||$stageStart<$start||$end<$start) return ['available'=>false];
    $steps=[];
    foreach(array_slice((array)($t['steps']??[]),0,32) as $entry) {
        if(!is_array($entry)) continue;
        $stage=(string)($entry['stage']??'');
        if(!in_array($stage,['queued','metadata','download','upload_prepare','transcribe','remote_busy','finalize','export_gp'],true)) continue;
        $row=['stage'=>$stage,'duration_ms'=>max(0,(int)($entry['duration_ms']??0))];
        foreach(['attempt','after_attempt','http_code'] as $key) if(isset($entry[$key])) $row[$key]=(int)$entry[$key];
        if(($entry['outcome']??'')==='midi_received') $row['outcome']='midi_received';
        $steps[]=$row;
    }
    return ['available'=>true,'version'=>'1.9.5','elapsed_ms'=>max(0,$end-$start),
        'stage_elapsed_ms'=>max(0,$end-$stageStart),'attempt'=>(int)($t['attempt']??0),'steps'=>$steps];
}
// TT_TAB_CONTROL_V1: job-scoped control, same anonymous test pool and original GP pipeline.
function tt_tab_request_id($rid): bool {
    return is_string($rid) && preg_match('/\A7ab02026[a-f0-9]{24}\z/D',$rid)===1;
}
function tt_tab_job($req): bool {
    return is_array($req) && ($req['client_kind']??'')==='android' &&
        ($req['client_hash']??'')===ANDROID_TEST_OWNER && tt_tab_request_id($req['request_id']??null) &&
        in_array($req['source_type']??'',['link','file'],true) && empty($req['variant_of']);
}
function tt_tab_ready(array $config,$hb): bool {
    return ($hb['tab_control_version']??0)===1 && !empty($hb['tab_control_local_ready']) &&
        rtrim((string)($config['muscriptorBaseUrl']??''),'/')==='http://127.0.0.1:8222';
}
function tt_tab_cancel_path(string $root,string $rid,string $owner): string {
    $name=$owner===ANDROID_TEST_OWNER?$rid:hash('sha256',$owner."\n".$rid);
    return $root.'/tab-cancelled-requests/'.$name.'.cancel';
}
// Called only while holding the existing queue.lock. A bounded tombstone closes
// the race between Cancel and an upload/start POST that has not committed yet.
function tt_tab_block_late_start(string $root,string $rid,string $owner): void {
    $folder=$root.'/tab-cancelled-requests';
    if (!is_dir($folder) && !@mkdir($folder,0770) && !is_dir($folder)) api_error('Cannot save cancellation.',500,'cancel_write_failed');
    $count=0;
    foreach(glob($folder.'/*.cancel')?:[] as $path) {
        if (!preg_match('/\A(?:7ab02026[a-f0-9]{24}|[a-f0-9]{64})\.cancel\z/D',basename($path))) continue;
        if ((int)@filemtime($path)<time()-86400) @unlink($path);
        if(is_file($path)) ++$count;
    }
    $path=tt_tab_cancel_path($root,$rid,$owner);
    if(is_file($path)) return;
    if($count>=4096) api_error('Cancellation storage busy. Retry later.',503,'cancel_storage_busy');
    $f=@fopen($path,'x'); if($f) fclose($f);
    clearstatcache(true,$path);
    if(!is_file($path)) api_error('Cannot save cancellation.',500,'cancel_write_failed');
}
function tt_tab_cancel(array $config,string $root,string $owner): void {
    $rid=$_POST['request_id']??''; $id=$_POST['job']??'';
    if(!tt_tab_request_id($rid) || !is_string($id) || ($id!=='' && !preg_match('/\A[a-f0-9]{32}\z/D',$id))) api_error('Invalid cancellation request.',400,'invalid_request');
    $hb=read_json_file($root.'/worker-heartbeat.json')??[];
    if(($hb['tab_control_version']??0)!==1) api_error('Update analysis server first.',503,'cancel_not_ready');
    $lock=android_queue_lock($root);
    if($id==='') {
        foreach(glob($root.'/*',GLOB_ONLYDIR)?:[] as $dir) {
            if(!preg_match('/\A[a-f0-9]{32}\z/D',basename($dir))) continue;
            $r=read_json_file($dir.'/request.json');
            if(tt_tab_job($r) && android_owner_matches($r,$owner,true) && hash_equals($r['request_id'],$rid)) { $id=basename($dir); break; }
        }
        if($id==='') {
            tt_tab_block_late_start($root,$rid,$owner);
            api_send(['ok'=>true,'status'=>'cancelled','job_id'=>'']);
        }
    }
    $dir=job_dir($config,$id); $r=read_json_file($dir.'/request.json');
    if(!tt_tab_job($r) || !android_owner_matches($r,$owner,true) || !hash_equals($r['request_id'],$rid)) api_error('Job not found or expired.',404,'job_not_found');
    $s=read_json_file($dir.'/status.json'); if(!is_array($s)) api_error('Status updating.',503,'status_retry');
    $state=$s['state']??'';
    if($state==='done') api_send(['ok'=>true,'job_id'=>$id,'status'=>'completed']);
    if($state==='cancelled') api_send(['ok'=>true,'job_id'=>$id,'status'=>'cancelled']);
    if(!in_array($state,['queued','running','error'],true)) api_error('Status updating.',503,'status_retry');
    $marker=$dir.'/chord-cancel.request';
    $f=@fopen($marker,'x'); if($f) fclose($f);
    clearstatcache(true,$marker);
    if(!is_file($marker)) api_error('Cannot request cancellation.',500,'cancel_write_failed');
    if($state==='error' && ($s['error_code']??'')!=='chord_cancel_unconfirmed' && !is_file($dir.'/chord-ai.active')) api_send(['ok'=>true,'job_id'=>$id,'status'=>'failed']);
    // Only the worker acknowledges after releasing resources.
    api_send(['ok'=>true,'job_id'=>$id,'status'=>'cancelling'],202);
}
function tt_tab_progress(array &$out,string $dir,array $status): void {
    $duration=(float)($status['metadata']['duration']??0);
    if(!is_finite($duration)||$duration<0||$duration>14400) $duration=0;
    $out['duration_ms']=(int)round($duration*1000);
    if(($status['state']??'')!=='running'||($status['stage']??'')!=='transcribe'||!is_file($dir.'/chord-ai.active')) return;
    $p=read_json_file($dir.'/chord-ai.progress.json');
    if(!is_array($p)||($p['version']??null)!==1||!in_array($p['phase']??'',['preparing','transcribing','exporting'],true)) return;
    $d=$p['duration_ms']??-1; $n=$p['completed_chunks']??-1; $t=$p['total_chunks']??-1;
    $ms=$p['processed_ms']??-1; $elapsed=$p['generation_elapsed_ms']??-1; $updated=$p['updated_unix_ms']??-1;
    $age=is_int($updated)?max(0,(int)round(microtime(true)*1000)-$updated):14400001;
    if(!is_int($updated)||$updated<((int)@filemtime($dir.'/chord-ai.active'))*1000||$age>14400000||!is_int($d)||$d<=0||$d>14400000||!is_int($ms)||$ms<0||$ms>$d||!is_int($n)||!is_int($t)||$n<0||$n>$t||$t>4000||!is_int($elapsed)||$elapsed<0) return;
    $eta=$p['eta_ms']??null;
    if(!is_int($eta)||$eta<0||$eta>14400000||$n<2||$n>=$t||$p['phase']!=='transcribing') $eta=null;
    $out['duration_ms']=$d;
    $out['analysis_progress']=['phase'=>$p['phase'],'processed_ms'=>$ms,'completed_chunks'=>$n,'total_chunks'=>$t,'generation_elapsed_ms'=>$elapsed,'eta_ms'=>$eta,'sample_age_ms'=>$age];
}

function android_snapshot(string $dir,array $status,string $id): array {
    global $config;
    $state=(string)($status['state']??''); $stage=(string)($status['stage']??'');
    $req=read_json_file($dir.'/request.json') ?? [];
    $out=['ok'=>true,'job_id'=>$id,'status'=>'queued','progress'=>null,
        'instruments'=>array_values((array)($req['instruments']??[])), 'native_score'=>android_ai_native((array)($req['instruments']??[])),
        'source_job_id'=>(string)($req['variant_of']??$id),'arrangement_mode'=>(string)($req['arrangement_mode']??'easy'), 'arrangement_version'=>(string)($req['arrangement_version']??'legacy')];
    // Add metadata for TAB v1 (including jobs made by old APKs) and explicit-model variants.
    // Do not change the Chord/legacy response shape.
    if(tt_tab_job($req)||array_key_exists('ai_model',$req)) $out['ai_model']=android_model_saved($req);
    if($state==='done'&&!android_model_result_verified($req,$status)) {
        $out['status']='failed';
        $out['error']='AI model result could not be verified. Please analyse again.';
    }
    elseif($state==='error'||$state==='cancelled') {
        $out['status']='failed';
        $error=(string)($status['error']??'');
        $out['error']=!empty($req['variant_of']) ? 'Xuat phien ban GP that bai. Co the thu lai tu MIDI goc. Xem gp-export.stderr.txt tren may chu.' : (str_contains($error,'MuScriptor HTTP 429') ? 'May chu AI dang gioi han luot (HTTP 429). Hay thu lai sau.' :
            (str_contains($error,'MuScriptor HTTP') ? 'May chu AI tra loi loi. Hay thu lai sau.' :
            (($status['error_code']??'')==='worker_restarted' ? 'Worker vua khoi dong lai. Hay gui lai yeu cau.' : 'Xu ly am thanh hoac xuat GP that bai. Xem log worker tren may chu.')));
        if(empty($req['variant_of']) && $error==='File khong co luong am thanh.') $out['error']='File khong co luong am thanh.';
        if(array_key_exists('ai_model',$req)&&($status['error_code']??'')==='model_unavailable') $out['error']='Selected AI model unavailable or response not verified. Please retry when ready.';
    }
    elseif($state==='done') { $out['status']='completed'; $out['progress']=100; $out['result']=android_result($dir,$status,$id); }
    elseif($state==='running') {
        // Worker percentages are stage markers, not measured inference percentages.
        $out['status']=in_array($stage,['metadata','download','upload_prepare'],true)?'downloading':(in_array($stage,['finalize','export_gp'],true)?'syncing':'processing');
    } elseif($state!=='queued') api_error('Trang thai job khong hop le.',503,'status_retry');
    if(tt_tab_job($req)) {
        if($state==='cancelled') { $out['status']='cancelled'; unset($out['error']); }
        elseif((in_array($state,['queued','running'],true)&&is_file($dir.'/chord-cancel.request'))||($state==='error'&&($status['error_code']??'')==='chord_cancel_unconfirmed')) { $out['status']='cancelling'; unset($out['error']); }
        if(!in_array($out['status'],['cancelled','cancelling','failed'],true)) tt_tab_progress($out,$dir,$status);
    }
    if($out['status']==='queued') $out=array_merge($out,android_queue_details($config,$id));
    $out['server_stage']=$stage;
    $out['server_timing']=android_timing($status);
    $out['api_ms']=round((hrtime(true)-$GLOBALS['androidApiStarted'])/1000000,1);
    return $out;
}
$config=load_muscriptor_config(); $mobile=android_config();
$action=(string)($_GET['action']??'health'); $method=(string)($_SERVER['REQUEST_METHOD']??'');
if($action==='health'&&$method==='GET') {
    $heartbeat=read_json_file(storage_root($config).'/worker-heartbeat.json');
    $tools=tools_status($config);
    $tools['node']=is_file(tools_root($config).'/node.exe');
    $tools['alphaTab']=is_file(app_root().'/vendor/alphatab/alphaTab.core.min.mjs');
    $variantReady=($heartbeat['worker_build']??'')===ANDROID_ARRANGEMENT_VERSION && !empty($heartbeat['android_variants']);
    $ready=$variantReady && ($heartbeat['version']??'')===ANDROID_VERSION && time()-(int)($heartbeat['updated_at_unix']??0)<=30;
    $models=$ready?android_model_available($config,$heartbeat):[];
    api_send(['ok'=>true,'version'=>ANDROID_VERSION,'modelSelectionVersion'=>ANDROID_MODEL_SELECTION_VERSION,'modelSelectionReady'=>count($models)>0,'availableModels'=>$models,'enabled'=>!empty($mobile['enabled'])&&($mobile['mode']??'')==='test'&&!empty($config['enabled']),
        'mode'=>'test','tabControlVersion'=>1,'tabControlReady'=>tt_tab_ready($config,$heartbeat),'authRequired'=>false,'arrangementVersion'=>ANDROID_ARRANGEMENT_VERSION,'defaultMode'=>ANDROID_DEFAULT_MODE,'arrangementModes'=>$variantReady?ANDROID_MODES:[], 'variantExport'=>$variantReady,
        'workerReady'=>$ready,'queueVersion'=>1,'queueReady'=>android_queue_worker_ready($heartbeat),'maxJobsPerInstallation'=>1,'acceptedLinkProviders'=>['youtube','tiktok','facebook'],'instrumentSelectionVersion'=>android_ai_ready($config,$heartbeat)?1:0,'tools'=>$tools,'maxAudioBytes'=>ANDROID_MAX_AUDIO,
        'phpUploadMax'=>ini_get('upload_max_filesize'),'phpPostMax'=>ini_get('post_max_size'),
        'maxQueuedJobs'=>max(1,min(10,(int)($config['maxQueuedJobs']??3))),
        'maxJobsPerClientPerHour'=>max(0,(int)($config['maxJobsPerClientPerHour']??0)),'outputFormat'=>'gp','songAudioPlayback'=>true,'songAudioVersion'=>'1.9.3','songAudioMaxBytes'=>ANDROID_MAX_AUDIO,'timingVersion'=>'1.9.5','workerTimingVersion'=>(string)($heartbeat['timing_version']??''),'api_ms'=>round((hrtime(true)-$androidApiStarted)/1000000,1)]);
}
if(!in_array($action,['start','status','download','variant','audio_info','audio_download','cancel'],true)) api_error('Unknown action.',404,'unknown_action');
if($method!==(in_array($action,['start','variant','cancel'],true)?'POST':'GET')) api_error('Method not allowed.',405,'method_not_allowed');
// Legacy mode is retained for older APKs and Chord AI. Queue v1 isolates new TAB jobs
// by installation token, not a verified account. It is not full production authentication.
if(empty($mobile['enabled'])||($mobile['mode']??'')!=='test') api_error('API Android test dang tat.',503,'android_test_disabled');
$owner=android_queue_owner();
if($action==='cancel') { if(empty($config['enabled'])) api_error('Analysis disabled.',503,'feature_disabled'); tt_tab_cancel($config,storage_root($config),$owner); }
// Optional song playback: reuse the exact MP3 sent to AI. No new job or AI request.
if(in_array($action,['audio_info','audio_download'],true)) {
    $id=validate_job_id((string)($_GET['job']??''));
    [$dir,$status]=android_job($config,$owner,$id);
    $req=read_json_file($dir.'/request.json')??[];
    if(!empty($req['variant_of'])) api_error('Use the original analysis job ID.',400,'invalid_source_job');
    if(($status['state']??'')!=='done') api_error('Job not completed.',409,'not_ready');
    $path=$dir.'/audio.mp3';
    $f=@fopen($path,'rb');
    if(!$f) api_error('Original audio expired or unavailable.',410,'source_audio_missing');
    $stat=fstat($f); $size=(int)($stat['size']??0);
    if($size<1||$size>ANDROID_MAX_AUDIO) { fclose($f); api_error('Original audio size invalid.',410,'source_audio_missing'); }
    if($action==='audio_info') {
        $hash=hash_init('sha256'); hash_update_stream($hash,$f); fclose($f);
        api_send(['ok'=>true,'job_id'=>$id,'size_bytes'=>$size,'sha256'=>hash_final($hash),'download_url'=>'?action=audio_download&job='.$id]);
    }
    header('Content-Type: audio/mpeg');
    header('Content-Length: '.$size);
    header('Content-Disposition: attachment; filename="song.mp3"');
    fpassthru($f); fclose($f); exit;
}
if($action==='variant') {
    // Only an existing, completed Android source job can create variants. No upload or AI call.
    $sourceId=$_POST['source_job_id']??''; $mode=$_POST['arrangement_mode']??'';
    if(!is_string($sourceId)||!is_string($mode)) api_error('Tham so khong hop le.',400,'invalid_mode');
    $id=validate_job_id($sourceId);
    if(!in_array($mode,ANDROID_MODES,true)) api_error('Che do Guitar TAB khong hop le.',400,'invalid_mode');
    $root=ensure_storage($config); $lock=android_queue_lock($root);
    cleanup_old_jobs($config);
    [$parent,$parentStatus]=android_job($config,$owner,$id);
    $parentReq=read_json_file($parent.'/request.json')??[];
    if(android_ai_native((array)($parentReq['instruments']??[]))) api_error('Native instrument score has no Guitar TAB variants.',400,'native_score_no_variant');
    if(!empty($parentReq['variant_of'])) api_error('Can ma job phan tich goc.',400,'invalid_source_job');
    if(($parentStatus['state']??'')!=='done') api_error('Job goc chua hoan tat.',409,'not_ready');
    android_model_require_result($parentReq,$parentStatus);
    if(android_mode_revision_ok($parentReq,$mode) && ($parentReq['arrangement_mode']??'')===$mode && is_file($parent.'/result.gp') && filesize($parent.'/result.gp')>0 && filesize($parent.'/result.gp')<=ANDROID_MAX_GP) api_send(android_snapshot($parent,$parentStatus,$id));
    $jobs=list_job_summaries($config,true);
    $active=android_active_jobs($jobs);
    // Reuse ready/pending variants, even when another job is active. Failed variants may retry.
    foreach($jobs as $j) {
        if(!android_owner_matches($j,$owner)||!in_array($j['state'],['done','queued','running'],true)) continue;
        $child=$root.'/'.$j['job_id']; $r=read_json_file($child.'/request.json')??[];
        if(($r['client_kind']??'')==='android'&&($r['variant_of']??'')===$id&&($r['arrangement_mode']??'')===$mode&&android_mode_revision_ok($r,$mode)&&
            ($r['ai_model']??null)===($parentReq['ai_model']??null)) {
            [$d,$st]=android_job($config,$owner,$j['job_id']);
            if($j['state']==='done'&&(!is_file($d.'/result.gp')||filesize($d.'/result.gp')<1||filesize($d.'/result.gp')>ANDROID_MAX_GP||!android_model_result_verified($r,$st))) continue;
            api_send(android_snapshot($d,$st,$j['job_id']));
        }
    }
    $midi=$parent.'/result.mid'; $size=is_file($midi)?filesize($midi):false;
    if(!$size||$size<=14||$size>ANDROID_MAX_GP) api_error('MIDI goc da het han hoac khong con. Hay phan tich lai.',410,'source_midi_missing');
    if(empty($config['enabled'])) api_error('Chuc nang phan tich dang tat.',503,'feature_disabled');
    android_queue_admit($active,$owner);
    if(count($active)>=max(1,min(10,(int)($config['maxQueuedJobs']??3)))) api_error('Hang doi dang day.',429,'queue_full');
    $hb=read_json_file($root.'/worker-heartbeat.json');
    android_queue_assert_worker($owner,$hb);
    $running=count(array_filter($active,static fn($j)=>$j['state']==='running'))>0;
    if(($hb['worker_build']??'')!==ANDROID_ARRANGEMENT_VERSION||empty($hb['android_variants'])||($hb['version']??'')!==ANDROID_VERSION||(!$running&&time()-(int)($hb['updated_at_unix']??0)>30)) api_error('Worker V1.9.2 chua san sang.',503,'worker_not_ready');
    if(!is_file(tools_root($config).'/node.exe')||!is_file(app_root().'/server/android-score-modes.mjs')) api_error('Thieu cong cu xuat GP V1.9.2.',503,'tools_missing');
    $childId=bin2hex(random_bytes(16)); $child=$root.'/'.$childId; $now=time();
    if(!@mkdir($child,0770)) api_error('Khong tao duoc job.',500,'job_create');
    try {
        // Copy bounded MIDI before publishing status, so retention of the parent cannot interrupt conversion.
        if(!@copy($midi,$child.'/result.mid')||filesize($child.'/result.mid')!==$size) throw new RuntimeException('MIDI copy failed');
        $childReq=['job_id'=>$childId,'source_type'=>'midi_variant','variant_of'=>$id,
            'instruments'=>array_values((array)($parentReq['instruments']??[])), 'arrangement_mode'=>$mode,'arrangement_version'=>ANDROID_ARRANGEMENT_VERSION,'client_kind'=>'android','client_hash'=>ANDROID_TEST_OWNER,'tab_owner_hash'=>android_store_owner($owner),'created_at_unix'=>$now];
        if(array_key_exists('ai_model',$parentReq)) $childReq['ai_model']=$parentReq['ai_model'];
        write_json_atomic($child.'/request.json',$childReq);
        $st=['job_id'=>$childId,'state'=>'queued','stage'=>'queued','progress'=>2,'message'=>'Dang cho xuat GP tu MIDI da co.',
            'created_at_unix'=>$now,'updated_at_unix'=>$now,'created_at'=>gmdate('c',$now),'updated_at'=>gmdate('c',$now),
            'queue_order'=>android_next_queue_order($jobs),'timing'=>android_new_timing(),'metadata'=>$parentStatus['metadata']??null,'files'=>['audio'=>false,'midi'=>true,'gp'=>false]];
        // The source MIDI was already attested; a variant never invokes a model.
        if(array_key_exists('ai_model',$childReq)) $st['ai_model_used']=$parentStatus['ai_model_used'];
        write_json_atomic($child.'/status.json',$st);
    } catch(Throwable $e) { delete_tree($child); api_error('Khong tao duoc phien ban GP.',500,'job_write'); }
    api_send(android_snapshot($child,$st,$childId),202);
}
if($action!=='start') {
    $id=validate_job_id((string)($_GET['job']??''));
    [$dir,$status]=android_job($config,$owner,$id);
    if($action==='status') api_send(android_snapshot($dir,$status,$id));
    if(($status['state']??'')!=='done') api_error('Job chua hoan tat.',409,'not_ready');
    $result=android_result($dir,$status,$id);
    $f=@fopen($dir.'/result.gp','rb'); if(!$f) api_error('File khong ton tai.',404,'result_missing');
    header('Content-Type: application/octet-stream');
    header('Content-Length: '.$result['size_bytes']);
    header("Content-Disposition: attachment; filename=score.gp; filename*=UTF-8''".rawurlencode($result['file_name']));
    fpassthru($f); fclose($f); exit;
}
if(empty($config['enabled'])) api_error('Chuc nang phan tich dang tat.',503,'feature_disabled');
if(empty($_POST)&&empty($_FILES)&&(int)($_SERVER['CONTENT_LENGTH']??0)>0) api_error('File vuot gioi han upload PHP/IIS.',413,'upload_limit');
$instruments=android_ai_instruments($_POST['instruments']??[]);
$source=(string)($_POST['source_type']??'');
if(!in_array($source,['link','file'],true)) api_error('Nguon khong duoc ho tro.',400,'source_invalid');
if(!filter_var($_POST['rightsConfirmed']??false,FILTER_VALIDATE_BOOLEAN)) api_error('Can xac nhan quyen xu ly am thanh.',400,'rights_required');
if(($_POST['output_format']??'gp')!=='gp') api_error('API nay xuat Guitar Pro .gp.',400,'format_invalid');
$clientRequestId=(string)($_POST['request_id']??'');
if(!preg_match('/\A[a-f0-9]{32}\z/D',$clientRequestId)) api_error('Ma yeu cau khong hop le.',400,'invalid_request_id');
if($owner!==ANDROID_TEST_OWNER && !tt_tab_request_id($clientRequestId)) api_error('Invalid TAB queue request.',400,'invalid_request_id');
$requestedModel=android_model_requested($_POST,$clientRequestId);
$url=''; $upload=null; $title='Ban_nhac';
if($source==='link') {
    $videoLink=android_video_link($_POST['source_url']??null);
    if($videoLink===null) api_error('Chi chap nhan link video YouTube, TikTok hoac Facebook hop le.',400,'invalid_video_url');
    $url=$videoLink['url'];
} else {
    $upload=$_FILES['audio']??null;
    if(!is_array($upload)||($upload['error']??-1)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name'])) api_error('Khong nhan duoc file am thanh/video. Kiem tra upload_max_filesize/post_max_size.',400,'upload_failed');
    $size=filesize($upload['tmp_name']); $limit=min(ANDROID_MAX_AUDIO,(int)($config['maxAudioBytes']??ANDROID_MAX_AUDIO));
    if(!$size||$size>$limit) api_error('File am thanh/video vuot gioi han 100 MB hoac rong.',413,'audio_size');
    $name=(string)($upload['name']??''); $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    if(!in_array($ext,['mp3','wav','flac','m4a','aac','ogg','opus','wma','amr','aiff','aif','webm','m4b','mp4','mkv','avi','mov','wmv','3gp','mpeg','mpg'],true)) api_error('Dinh dang am thanh/video khong duoc ho tro.',400,'audio_format');
    $title=android_title(pathinfo($name,PATHINFO_FILENAME));
}
$tools=tools_status($config); if(in_array(false,$tools,true)||!is_file(tools_root($config).'/node.exe')||!is_file(app_root().'/vendor/alphatab/alphaTab.core.min.mjs')) api_error('Thieu cong cu Android test tren IIS.',503,'tools_missing');
$root=ensure_storage($config); $lock=android_queue_lock($root);
if(tt_tab_request_id($clientRequestId)) {
    $block=tt_tab_cancel_path($root,$clientRequestId,$owner);
    if(is_file($block)) api_error('Analysis cancelled.',409,'tab_cancelled');
    if(!tt_tab_ready($config,read_json_file($root.'/worker-heartbeat.json'))) api_error('Update analysis server first.',503,'tab_control_not_ready');
}
cleanup_old_jobs($config);
$jobs=list_job_summaries($config,true);
$active=android_active_jobs($jobs);
foreach($jobs as $j) {
    // Legacy pending requests can be resumed after an APK update by their exact random request ID.
    if(!android_owner_matches($j,$owner,tt_tab_request_id($clientRequestId))) continue;
    $dir=$root.'/'.$j['job_id']; $req=read_json_file($dir.'/request.json');
    if(($req['client_kind']??'')!=='android') continue;
    if(hash_equals((string)($req['request_id']??''),$clientRequestId)) {
        // A repeated request ID cannot change models. Missing == legacy Small.
        if(android_model_saved($req)!==($requestedModel??'small')) api_error('Request AI model changed.',409,'request_model_changed');
        if(array_values((array)($req['instruments']??[]))!==$instruments) api_error('Request instruments changed.',409,'request_instruments_changed');
        if(($req['source_type']??'')!==$source || ($source==='link' && ($req['url']??'')!==$url)) api_error('Request source changed.',409,'request_source_changed');
        [$dir,$status]=android_job($config,$owner,$j['job_id']); api_send(android_snapshot($dir,$status,$j['job_id']));
    }
}
android_queue_admit($active,$owner);
$heartbeat=read_json_file($root.'/worker-heartbeat.json');
android_queue_assert_worker($owner,$heartbeat);
if($requestedModel!==null&&!in_array($requestedModel,android_model_available($config,$heartbeat),true)) api_error('Selected AI model unavailable. Update worker or wait for readiness.',503,'model_unavailable');
if($instruments && !android_ai_ready($config,$heartbeat)) api_error('Instrument selection unavailable. Update Worker first.',503,'instrument_worker_not_ready');
$hasRunning=count(array_filter($active,static fn($j)=>$j['state']==='running'))>0;
if(($heartbeat['worker_build']??'')!==ANDROID_ARRANGEMENT_VERSION||empty($heartbeat['android_variants'])||($heartbeat['version']??'')!==ANDROID_VERSION||(!$hasRunning&&time()-(int)($heartbeat['updated_at_unix']??0)>30)) api_error('Worker Android test chua san sang.',503,'worker_not_ready');
if(count($active)>=max(1,min(10,(int)($config['maxQueuedJobs']??3)))) api_error('Hang doi dang day. Hay thu lai sau.',429,'queue_full');
$limit=(int)($config['maxJobsPerClientPerHour']??0);
if($limit>0 && count(array_filter($jobs,static fn($j)=>$j['created_at_unix']>=time()-3600&&android_owner_matches($j,$owner)))>=min(1000,$limit)) api_error('Da dat gioi han theo gio.',429,'rate_limited');
$id=bin2hex(random_bytes(16)); $dir=$root.'/'.$id;
if(!@mkdir($dir,0770)) api_error('Khong tao duoc job.',500,'job_create');
$now=time();
try {
    if($source==='file'&&!move_uploaded_file($upload['tmp_name'],$dir.'/input.upload')) throw new RuntimeException('upload move failed');
    $request=['job_id'=>$id,'url'=>$url,'source_type'=>$source,'instruments'=>$instruments,'arrangement_mode'=>ANDROID_DEFAULT_MODE,'arrangement_version'=>ANDROID_ARRANGEMENT_VERSION,'client_kind'=>'android','client_hash'=>ANDROID_TEST_OWNER,'tab_owner_hash'=>android_store_owner($owner),'request_id'=>$clientRequestId,'title'=>$title,'created_at_unix'=>$now,'created_at'=>gmdate('c',$now),'rights_confirmed'=>true];
    if($requestedModel!==null) $request['ai_model']=$requestedModel;
    write_json_atomic($dir.'/request.json',$request);
    $status=['job_id'=>$id,'state'=>'queued','stage'=>'queued','progress'=>2,'message'=>'Da them vao hang doi.','created_at_unix'=>$now,'updated_at_unix'=>$now,'created_at'=>gmdate('c',$now),'updated_at'=>gmdate('c',$now),'queue_order'=>android_next_queue_order($jobs),'timing'=>android_new_timing(),'metadata'=>null,'files'=>['audio'=>false,'midi'=>false,'gp'=>false]];
    write_json_atomic($dir.'/status.json',$status);
} catch(Throwable $e) { delete_tree($dir); api_error('Khong ghi duoc du lieu job.',500,'job_write'); }
api_send(android_snapshot($dir,$status,$id),202);
