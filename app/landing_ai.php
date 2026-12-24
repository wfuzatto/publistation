<?php
declare(strict_types=1);

function landing_slug(string $value): string {
    $ascii=strtr(mb_strtolower(trim($value),'UTF-8'),['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n','ý'=>'y']);
    return trim((string)preg_replace('/[^a-z0-9]+/','-',$ascii),'-');
}

function validate_landing_draft(array $draft): array {
    $limits=['title'=>160,'headline'=>200,'body'=>12000,'offer'=>160];
    $result=[];
    foreach($limits as $field=>$limit) {
        $value=$draft[$field]??null;
        if(!is_string($value) || trim($value)==='' || mb_strlen(trim($value))>$limit)
            throw new RuntimeException('Confira o nome, título, descrição e oferta da landing page.');
        $result[$field]=trim($value);
    }
    $slug=landing_slug(is_string($draft['slug']??null)&&trim($draft['slug'])!==''?$draft['slug']:$result['title']);
    if($slug==='' || strlen($slug)>160) throw new RuntimeException('Informe um slug válido com até 160 caracteres.');
    $result['slug']=$slug;
    return $result;
}

function generate_landing_draft(string $topic,string $key,string $model,?callable $transport=null): array {
    $topic=trim($topic);
    if($topic==='' || mb_strlen($topic)>300) throw new RuntimeException('Informe um tema com até 300 caracteres.');
    if($key==='') {
        $title=mb_substr($topic,0,140);
        return validate_landing_draft(['title'=>$title,'slug'=>landing_slug($title) ?: 'oferta',
            'headline'=>'Sua próxima estadia · '.$title,
            'body'=>'Conheça nossa proposta para '.$title.'. Fale com a equipe do hotel para consultar datas, condições e disponibilidade.',
            'offer'=>'Consultar disponibilidade']);
    }
    $payload=['model'=>$model,'response_format'=>['type'=>'json_object'],'messages'=>[
        ['role'=>'system','content'=>'Crie um rascunho de landing page de hotelaria em português brasileiro. Responda em JSON com title (nome interno), slug (URL curta), headline (título), body (descrição) e offer (chamada para ação). Não invente preços, disponibilidade ou benefícios específicos.'],
        ['role'=>'user','content'=>$topic]
    ]];
    if($transport!==null) $response=$transport($payload,$key);
    else {
        if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL é necessária para gerar o rascunho.');
        $ch=curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>35,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $raw=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
        if($raw===false || $status<200 || $status>=300) throw new RuntimeException('A API de IA não respondeu. Verifique a chave, o modelo e a conexão.');
        $response=json_decode((string)$raw,true);
    }
    $choice=$response['choices'][0]??null;
    if(!is_array($choice) || ($choice['finish_reason']??'stop')==='length' || !empty($choice['message']['refusal']))
        throw new RuntimeException('A IA não concluiu o rascunho. Tente outro tema.');
    $content=$choice['message']['content']??null;
    $draft=is_string($content)?json_decode($content,true):null;
    if(!is_array($draft)) throw new RuntimeException('A IA retornou um rascunho inválido.');
    return validate_landing_draft($draft);
}
