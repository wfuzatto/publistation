<?php
declare(strict_types=1);
require_once __DIR__.'/ai_campaigns.php';

function ai_uploaded_image(string $field): array {
    $file=$_FILES[$field]??null;
    if(!$file || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || ($file['size']??0)>4*1024*1024 || !is_uploaded_file($file['tmp_name']))
        throw new RuntimeException('Selecione uma imagem PNG, JPEG ou WebP de até 4 MB.');
    $bytes=file_get_contents($file['tmp_name']); $info=$bytes!==false?@getimagesizefromstring($bytes):false;
    if(!$info || !in_array($info['mime']??'',['image/png','image/jpeg','image/webp'],true) || $info[0]>8000 || $info[1]>8000)
        throw new RuntimeException('Imagem inválida ou dimensões excessivas.');
    return [$info['mime'],$bytes];
}
function ai_save_settings(int $tenant,array $input): void {
    $provider=(string)($input['provider']??''); $mode=(string)($input['art_mode']??'');
    if(!in_array($provider,['openai','ollama'],true) || !in_array($mode,['template','openai'],true)) throw new RuntimeException('Provedor ou modo de arte inválido.');
    $models=['ai_agent_openai_model','ai_ollama_model','ai_image_model']; $values=[];
    foreach($models as $model) {
        $v=trim((string)($input[$model]??''));
        if($v!=='' && !preg_match('/^[a-zA-Z0-9_.:\\/-]{1,100}$/D',$v)) throw new RuntimeException('Nome de modelo inválido.');
        $values[$model]=$v;
    }
    if(($provider==='ollama' && $values['ai_ollama_model']==='') || ($provider==='openai' && $values['ai_agent_openai_model']==='') || ($mode==='openai' && $values['ai_image_model']===''))
        throw new RuntimeException('Informe o modelo dos provedores selecionados.');
    foreach(['ai_monthly_cents'=>100000000,'ai_monthly_calls'=>10000,'ai_text_estimate_cents'=>1000000,'ai_image_estimate_cents'=>1000000,'ai_min_score'=>100] as $key=>$max) {
        $raw=(string)($input[$key]??'');
        if(!ctype_digit($raw) || (int)$raw>$max || ($key==='ai_monthly_calls' && (int)$raw<1)) throw new RuntimeException('Limite inválido em '.$key.'.');
        $values[$key]=$raw;
    }
    $color=(string)($input['color']??''); $voice=trim((string)($input['voice']??''));
    if(!preg_match('/^#[0-9a-fA-F]{6}$/D',$color) || mb_strlen($voice)>1000) throw new RuntimeException('Cor ou orientação de marca inválida.');
    $values+=['ai_text_provider'=>$provider,'ai_art_mode'=>$mode,'ai_brand_color'=>$color,'ai_brand_voice'=>$voice,
        'ai_proactive'=>isset($input['proactive'])?'1':'0','ai_auto_analysis'=>isset($input['auto_analysis'])?'1':'0'];
    foreach($values as $key=>$value) {
        if($value==='') db()->prepare('DELETE FROM settings WHERE tenant_id=? AND setting_key=?')->execute([$tenant,$key]);
        else setting_put($tenant,$key,$value);
    }
}
function ai_handle_action(string $action,int $tenant,int $user,array $input): int {
    $id=(int)($input['plan_id']??0);
    switch($action) {
        case 'ai_settings': ai_save_settings($tenant,$input); return 0;
        case 'ai_brand_upload':
            $kind=(string)($input['kind']??''); if(!in_array($kind,['photo','logo'],true)) throw new RuntimeException('Tipo de material inválido.');
            [$mime,$bytes]=ai_uploaded_image('image');
            $asset=ai_asset_store($tenant,null,$kind,$mime,$bytes,true); setting_put($tenant,'ai_brand_'.$kind,(string)$asset); return 0;
        case 'ai_create':
            $op=(int)($input['opportunity_id']??0);
            return ai_create_plan($tenant,(string)($input['brief']??''),ai_cities((string)($input['cities']??'')),$op?:null);
        case 'ai_save':
            ai_save_draft($tenant,$id,(array)($input['content']??[]),ai_cities((string)($input['cities']??''))); return $id;
        case 'ai_refresh': ai_refresh_audience($tenant,$id); return $id;
        case 'ai_refine': ai_request_refinement($tenant,$id,(string)($input['request']??'')); return $id;
        case 'ai_include':
            $q=db()->prepare("UPDATE ai_audience a JOIN ai_plans p ON p.tenant_id=a.tenant_id AND p.id=a.plan_id SET a.included=? WHERE a.tenant_id=? AND a.plan_id=? AND a.lead_id=? AND p.status='review'");
            $q->execute([isset($input['included'])?1:0,$tenant,$id,(int)($input['lead_id']??0)]); return $id;
        case 'ai_art':
            ai_rebuild_art($tenant,$id); return $id;
        case 'ai_art_upload':
            [$mime,$bytes]=ai_uploaded_image('image'); ai_replace_art($tenant,$id,$mime,$bytes); return $id;
        case 'ai_retry': ai_retry_job($tenant,$id); return $id;
        case 'ai_approve':
            if(empty($input['confirmed'])) throw new RuntimeException('Confirme a revisão de conteúdo, arte e público.');
            ai_approve($tenant,$id,$user,(string)($input['start_at']??''),['name'=>$input['wa_name']??'',
                'language'=>$input['wa_language']??'pt_BR','components'=>$input['wa_components']??'','approved'=>isset($input['wa_approved'])],isset($input['experiment'])); return $id;
        case 'ai_activate':
            if(empty($input['confirmed'])) throw new RuntimeException('Confirme a ativação do fluxo.');
            ai_activate($tenant,$id); return $id;
        case 'ai_pause': ai_pause($tenant,$id); return $id;
        case 'ai_costs': ai_set_costs($tenant,$id,$input); return $id;
        case 'ai_analysis': ai_request_analysis($tenant,$id); return $id;
        case 'ai_task_done':
            $q=db()->prepare("UPDATE ai_tasks SET status='done' WHERE tenant_id=? AND plan_id=? AND id=? AND status='open'");
            $q->execute([$tenant,$id,(int)($input['task_id']??0)]); return $id;
        default: throw new RuntimeException('Ação de IA inválida.');
    }
}
