<?php
declare(strict_types=1);
$server=stream_socket_server('tcp://127.0.0.1:'.(getenv('PUBLISTATION_SMTP_PORT')?:'8083'),$errno,$error); if(!$server) { fwrite(STDERR,'Mock SMTP failed to bind'.PHP_EOL); exit(1); }
while($client=@stream_socket_accept($server,-1)) {
    fwrite($client,"220 PubliStation QA SMTP\r\n"); $data=false; $messageBytes=0; $message='';
    while(($line=fgets($client,2048))!==false) {
        $trim=rtrim($line,"\r\n");
        if($data) { if($trim==='.') {
            $parts=explode("\r\n\r\n",$message,2); $body=base64_decode((string)($parts[1]??''),false); $tracked=str_contains($body,'campaign_link=');
            file_put_contents(sys_get_temp_dir().'/publistation-mock-smtp.jsonl',json_encode(['bytes'=>$messageBytes,'unsubscribe'=>str_contains($message,'List-Unsubscribe:'),'tracked'=>$tracked]).PHP_EOL,FILE_APPEND|LOCK_EX);
            $qaSubject='Subject: =?UTF-8?B?'.base64_encode('Oferta QA').'?=';
            fwrite($client,str_contains($message,$qaSubject)&&!$tracked?"550 missing tracking link\r\n":"250 queued for QA\r\n"); $data=false;
        } else { $messageBytes+=strlen($line); $message.=$line; } continue; }
        $upper=strtoupper($trim);
        if(str_starts_with($upper,'EHLO')||str_starts_with($upper,'HELO')) fwrite($client,"250-mock.local\r\n250 OK\r\n");
        elseif(str_starts_with($upper,'MAIL FROM:')) fwrite($client,"250 sender ok\r\n");
        elseif(str_starts_with($upper,'RCPT TO:')) fwrite($client,"250 recipient ok\r\n");
        elseif($upper==='DATA') { fwrite($client,"354 send data\r\n"); $data=true; $message=''; $messageBytes=0; }
        elseif($upper==='QUIT') { fwrite($client,"221 bye\r\n"); break; }
        else fwrite($client,"250 ok\r\n");
    }
    fclose($client);
}
