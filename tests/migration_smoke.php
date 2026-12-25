<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

// Use an isolated database so DDL cannot affect application data.
$name='publistation_migration_'.bin2hex(random_bytes(8));
$dsn='mysql:host='.envv('DB_HOST','127.0.0.1').';port='.envv('DB_PORT','3306').';charset=utf8mb4';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$admin=new PDO($dsn,envv('DB_USERNAME','root'),envv('DB_PASSWORD'),$options);
$created=false;
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4"); $created=true;
    $pdo=new PDO($dsn.';dbname='.$name,envv('DB_USERNAME','root'),envv('DB_PASSWORD'),$options);
    migrate($pdo);
    $pdo->exec('ALTER TABLE opportunities DROP COLUMN occasion_scope, DROP COLUMN occasion_city, DROP COLUMN occasion_state, DROP COLUMN occasion_category');
    $pdo->exec('DROP TABLE ai_tasks,ai_dispatches,ai_enrollments,ai_flow_steps,ai_insights,ai_jobs,ai_usage,ai_audience,ai_assets,ai_plans');
    $pdo->exec('ALTER TABLE landing_pages DROP COLUMN hero_asset_id');
    $pdo->exec('DROP TABLE radar_discovery_jobs,radar_discovery_settings,radar_signals');
    $pdo->exec('ALTER TABLE opportunities DROP COLUMN radar_signal_id');
    $pdo->exec('DROP TABLE gateway_receipts,gateway_sync_state');
    $pdo->exec('ALTER TABLE deliveries DROP COLUMN provider_message_id, DROP COLUMN provider_status, DROP COLUMN gateway_checked_at');
    $pdo->exec('ALTER TABLE campaigns DROP COLUMN audience_spec');
    $pdo->exec('DELETE FROM schema_migrations WHERE version>=11');
    $pdo->exec("INSERT INTO tenants(name,slug) VALUES('Migration QA','migration-qa')");
    $tenant=(int)$pdo->lastInsertId();
    $q=$pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,body) VALUES(?,'Existing','email','Original')");
    $q->execute([$tenant]);
    $pdo->prepare("INSERT INTO hotels(tenant_id,name,city,state) VALUES(?,'Hotel QA','São Lourenço','MG')")->execute([$tenant]);
    $hotel=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO opportunities(tenant_id,hotel_id,city_name,state,event_name,event_date,campaign_start,rationale) VALUES(?,?,'Carmo de Minas','MG','Réveillon','2027-12-31','2027-11-01','Original')")->execute([$tenant,$hotel]);
    migrate($pdo);
    $version=(int)$pdo->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn();
    $campaign=$pdo->query('SELECT name,body,audience_spec FROM campaigns')->fetch();
    $scope=$pdo->query('SELECT occasion_scope FROM opportunities')->fetchColumn();
    if($scope!=='seasonal' || $version<15 || !$campaign || $campaign['name']!=='Existing' || $campaign['body']!=='Original' || $campaign['audience_spec']!==null)
        throw new RuntimeException('Falha ao migrar campanhas existentes do schema 10.');
    migrate($pdo);
    echo "PASS migração do schema 10 ao 15 preserva campanhas e é idempotente".PHP_EOL;
} finally {
    if($created) $admin->exec("DROP DATABASE `$name`");
}
