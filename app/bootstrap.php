<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
$runtimeConfig=__DIR__.'/runtime-config.php';
if(is_file($runtimeConfig)) {
    $values=require $runtimeConfig;
    if(!is_array($values)) throw new RuntimeException('Configuração de execução inválida.');
    foreach($values as $key=>$value) if(is_string($key) && is_string($value) && getenv($key)===false) putenv($key.'='.$value);
}
if (is_file(ROOT . '/.env')) {
    foreach (file(ROOT . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $value = trim($value);
        if (strlen($value) > 1 && $value[0] === '"' && str_ends_with($value, '"')) {
            $decoded=json_decode($value,true);
            $value=is_string($decoded)?$decoded:substr($value,1,-1);
        } elseif (strlen($value) > 1 && $value[0] === "'" && str_ends_with($value, "'")) {
            $value=str_replace(["\\'","\\\\"],["'","\\"],substr($value,1,-1));
        }
        if (getenv(trim($key)) === false) putenv(trim($key) . '=' . $value);
    }
}

function envv(string $key, string $fallback = ''): string { $v = getenv($key); return $v === false ? $fallback : $v; }
date_default_timezone_set(envv('APP_TIMEZONE','America/Sao_Paulo'));
function field(string $label,string $name,string $value='',string $type='text',string $placeholder=''): void { $autocomplete=$type==='password'?($label==='Senha'?' autocomplete="current-password"':' autocomplete="new-password"'):''; echo '<label>'.h($label).'<input type="'.h($type).'" name="'.h($name).'" value="'.h($value).'" placeholder="'.h($placeholder).'"'.$autocomplete.($type==='number'?' step="any"':'').'></label>'; }
function db(): PDO {
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    $host=envv('DB_HOST','127.0.0.1'); $fallback=envv('DB_FALLBACK_HOST');
    $connect=static function(string $server,string $port): PDO {
        $dsn='mysql:host='.$server.';port='.$port.';dbname='.envv('DB_DATABASE','publistation').';charset=utf8mb4';
        return new PDO($dsn,envv('DB_USERNAME','root'),envv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
    };
    try { $pdo=$connect($host,envv('DB_PORT','3306')); }
    catch(PDOException $e) {
        if($fallback==='' || ($fallback===$host && envv('DB_FALLBACK_PORT','3306')===envv('DB_PORT','3306')) || !in_array((int)($e->errorInfo[1]??0),[2002,2003],true)) throw $e;
        $pdo=$connect($fallback,envv('DB_FALLBACK_PORT','3306'));
    }
    migrate($pdo);
    return $pdo;
}
function migrate(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (version INT PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $version=(int)$pdo->query('SELECT COALESCE(MAX(version),0) FROM schema_migrations')->fetchColumn();
    if ($version>=15) return;
    $sql = [
      "CREATE TABLE IF NOT EXISTS tenants (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(160) NOT NULL, slug VARCHAR(180) NOT NULL UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS users (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL, password_hash VARCHAR(255) NOT NULL, role VARCHAR(24) NOT NULL DEFAULT 'owner', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_user_email (tenant_id,email), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS hotels (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, city VARCHAR(120) NOT NULL, state CHAR(2) NOT NULL, latitude DECIMAL(10,7) NULL, longitude DECIMAL(10,7) NULL, radius_km INT NOT NULL DEFAULT 150, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_hotel_tenant (tenant_id), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS cities (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, hotel_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, state CHAR(2) NOT NULL, latitude DECIMAL(10,7) NULL, longitude DECIMAL(10,7) NULL, distance_km DECIMAL(8,2) NOT NULL DEFAULT 0, population INT NULL, source VARCHAR(40) NOT NULL DEFAULT 'manual', UNIQUE KEY uq_city (tenant_id,hotel_id,name,state), KEY ix_city_tenant (tenant_id), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (hotel_id) REFERENCES hotels(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, hotel_id BIGINT UNSIGNED NOT NULL, city_name VARCHAR(120) NULL, state CHAR(2) NULL, event_date DATE NOT NULL, name VARCHAR(180) NOT NULL, category VARCHAR(32) NOT NULL DEFAULT 'municipal', source_url VARCHAR(500) NULL, verification VARCHAR(24) NOT NULL DEFAULT 'needs_review', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_events_tenant_date (tenant_id,event_date), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (hotel_id) REFERENCES hotels(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS opportunities (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, hotel_id BIGINT UNSIGNED NOT NULL, event_id BIGINT UNSIGNED NULL, city_name VARCHAR(120) NOT NULL, state CHAR(2) NOT NULL, event_name VARCHAR(180) NOT NULL, event_date DATE NOT NULL, distance_km DECIMAL(8,2) NOT NULL DEFAULT 0, score INT NOT NULL DEFAULT 0, campaign_start DATE NOT NULL, lead_days INT NOT NULL DEFAULT 0, rationale TEXT NOT NULL, status VARCHAR(24) NOT NULL DEFAULT 'suggested', generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_opp_tenant_date (tenant_id,event_date), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (hotel_id) REFERENCES hotels(id) ON DELETE CASCADE, FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS leads (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, hotel_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, email VARCHAR(190) NULL, phone VARCHAR(30) NULL, origin_city VARCHAR(120) NULL, source VARCHAR(80) NOT NULL DEFAULT 'manual', landing_slug VARCHAR(160) NULL, utm_source VARCHAR(160) NULL, utm_medium VARCHAR(160) NULL, utm_campaign VARCHAR(160) NULL, consent_at DATETIME NULL, stage VARCHAR(32) NOT NULL DEFAULT 'new', notes TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_leads_tenant_date (tenant_id,created_at), KEY ix_leads_tenant_email (tenant_id,email), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (hotel_id) REFERENCES hotels(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS campaigns (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, channel VARCHAR(20) NOT NULL, subject VARCHAR(200) NULL, body TEXT NOT NULL, status VARCHAR(24) NOT NULL DEFAULT 'draft', scheduled_at DATETIME NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_campaigns_tenant (tenant_id), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS deliveries (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, campaign_id BIGINT UNSIGNED NOT NULL, lead_id BIGINT UNSIGNED NOT NULL, provider_id VARCHAR(100) NULL, status VARCHAR(24) NOT NULL DEFAULT 'queued', error_text VARCHAR(500) NULL, sent_at DATETIME NULL, UNIQUE KEY uq_delivery (campaign_id,lead_id), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE, FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS landing_pages (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, title VARCHAR(160) NOT NULL, slug VARCHAR(160) NOT NULL, headline VARCHAR(200) NOT NULL, body TEXT NOT NULL, offer VARCHAR(160) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_landing_slug (tenant_id,slug), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS bookings (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, lead_id BIGINT UNSIGNED NULL, reference_code VARCHAR(80) NOT NULL, amount DECIMAL(10,2) NOT NULL DEFAULT 0, checkin DATE NULL, checkout DATE NULL, source VARCHAR(100) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_bookings_tenant (tenant_id), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS settings (tenant_id BIGINT UNSIGNED NOT NULL, setting_key VARCHAR(100) NOT NULL, setting_value MEDIUMTEXT NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (tenant_id,setting_key), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    if ($version<1) {
        foreach ($sql as $statement) $pdo->exec($statement);
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (1)');
    }
    if ($version<2) {
        $addColumn=static function(string $table,string $column,string $definition) use ($pdo): void {
            $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'); $q->execute([$table,$column]);
            if (!(int)$q->fetchColumn()) $pdo->exec('ALTER TABLE `'.$table.'` ADD COLUMN `'.$column.'` '.$definition);
        };
        $addColumn('leads','unsubscribe_token','CHAR(64) NULL');
        $addColumn('leads','unsubscribed_at','DATETIME NULL');
        $addColumn('campaigns','template_name','VARCHAR(180) NULL');
        $addColumn('campaigns','template_language','VARCHAR(12) NULL');
        $addColumn('events','source_snippet','TEXT NULL');
        $addColumn('events','discovery_query','VARCHAR(300) NULL');
        $addColumn('deliveries','claimed_at','DATETIME NULL');
        $addColumn('deliveries','attempts','TINYINT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('deliveries','last_attempt_at','DATETIME NULL');
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='leads' AND index_name='uq_lead_unsubscribe'");
        if (!(int)$q->fetchColumn()) $pdo->exec('ALTER TABLE leads ADD UNIQUE KEY uq_lead_unsubscribe (unsubscribe_token)');
        foreach($pdo->query('SELECT id FROM leads WHERE unsubscribe_token IS NULL') as $legacyLead) { $q=$pdo->prepare('UPDATE leads SET unsubscribe_token=? WHERE id=? AND unsubscribe_token IS NULL'); $q->execute([bin2hex(random_bytes(32)),$legacyLead['id']]); }
        $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NULL, entity_type VARCHAR(40) NOT NULL, entity_id BIGINT UNSIGNED NULL, action VARCHAR(60) NOT NULL, details MEDIUMTEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_activity_tenant_time (tenant_id,created_at), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS tracking_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, page_slug VARCHAR(160) NULL, lead_id BIGINT UNSIGNED NULL, event_type VARCHAR(32) NOT NULL, utm_source VARCHAR(160) NULL, utm_medium VARCHAR(160) NULL, utm_campaign VARCHAR(160) NULL, referrer_host VARCHAR(190) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY ix_tracking_tenant_time (tenant_id,created_at), KEY ix_tracking_page (tenant_id,page_slug), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (2)');
    }
    if($version<3) {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='users' AND column_name='must_change_password'");
        if(!(int)$q->fetchColumn()) $pdo->exec('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (3)');
    }
    if($version<4) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS municipal_search_jobs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, hotel_id BIGINT UNSIGNED NOT NULL, city_id BIGINT UNSIGNED NOT NULL, city_name VARCHAR(120) NOT NULL, state CHAR(2) NOT NULL, target_year SMALLINT UNSIGNED NOT NULL, status VARCHAR(24) NOT NULL DEFAULT 'queued', attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, last_error VARCHAR(300) NULL, queued_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, claimed_at DATETIME NULL, completed_at DATETIME NULL, UNIQUE KEY uq_municipal_city_year (tenant_id,city_id,target_year), KEY ix_municipal_worker (status,queued_at), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (hotel_id) REFERENCES hotels(id) ON DELETE CASCADE, FOREIGN KEY (city_id) REFERENCES cities(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (4)');
    }
    if($version<5) {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='leads' AND column_name='marketing_consent_at'");
        if(!(int)$q->fetchColumn()) $pdo->exec('ALTER TABLE leads ADD COLUMN marketing_consent_at DATETIME NULL');
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (5)');
    }
    if($version<6) {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='campaigns' AND column_name='template_components'");
        if(!(int)$q->fetchColumn()) $pdo->exec('ALTER TABLE campaigns ADD COLUMN template_components LONGTEXT NULL AFTER template_language');
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (6)');
    }
    if($version<7) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS opportunity_automation (tenant_id BIGINT UNSIGNED PRIMARY KEY, enabled TINYINT(1) NOT NULL DEFAULT 0, max_cities SMALLINT UNSIGNED NOT NULL DEFAULT 50, next_run_at DATETIME NULL, claimed_at DATETIME NULL, last_started_at DATETIME NULL, last_completed_at DATETIME NULL, last_city_discovery_at DATETIME NULL, last_generated_at DATETIME NULL, needs_generation TINYINT(1) NOT NULL DEFAULT 1, last_error VARCHAR(500) NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY ix_automation_due (enabled,next_run_at), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (7)');
    }
    if($version<8) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS worker_heartbeat (id TINYINT UNSIGNED PRIMARY KEY, last_started_at DATETIME NOT NULL, last_completed_at DATETIME NULL, last_error TINYINT(1) NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (8)');
    }
    if($version<9) {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='municipal_search_jobs' AND column_name='origin'");
        if(!(int)$q->fetchColumn()) $pdo->exec("ALTER TABLE municipal_search_jobs ADD COLUMN origin VARCHAR(16) NOT NULL DEFAULT 'manual' AFTER target_year");
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (9)');
    }
    if($version<10) {
        $columns=[['campaigns','landing_page_id','BIGINT UNSIGNED NULL'],['leads','campaign_id','BIGINT UNSIGNED NULL'],['tracking_events','campaign_id','BIGINT UNSIGNED NULL']];
        $check=$pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        foreach($columns as [$table,$column,$definition]) {
            $check->execute([$table,$column]);
            if(!(int)$check->fetchColumn()) {
                try { $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition"); }
                catch(PDOException $e) { if((int)($e->errorInfo[1]??0)!==1060) throw $e; }
            }
        }
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (10)');
    }
    if($version<11) {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='campaigns' AND column_name='audience_spec'");
        if(!(int)$q->fetchColumn()) {
            try { $pdo->exec('ALTER TABLE campaigns ADD COLUMN audience_spec TEXT NULL'); }
            catch(PDOException $e) { if((int)($e->errorInfo[1]??0)!==1060) throw $e; }
        }
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (11)');
    }
    if($version<12) {
        $columns=[['deliveries','provider_message_id','VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL'],['deliveries','provider_status','VARCHAR(32) NULL'],['deliveries','gateway_checked_at','DATETIME NULL']];
        $check=$pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        foreach($columns as [$table,$column,$definition]) {
            $check->execute([$table,$column]);
            if(!(int)$check->fetchColumn()) {
                try { $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition"); }
                catch(PDOException $e) { if((int)($e->errorInfo[1]??0)!==1060) throw $e; }
            }
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS gateway_sync_state (tenant_id BIGINT UNSIGNED PRIMARY KEY, after_id BIGINT UNSIGNED NOT NULL DEFAULT 0, last_attempt_at DATETIME NULL, last_success_at DATETIME NULL, last_error VARCHAR(200) NULL, FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS gateway_receipts (tenant_id BIGINT UNSIGNED NOT NULL, message_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, status VARCHAR(32) NOT NULL, status_rank TINYINT UNSIGNED NOT NULL, received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,message_id), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='tracking_events' AND index_name='ix_tracking_campaign_lead'");
        if(!(int)$q->fetchColumn()) {
            try { $pdo->exec('ALTER TABLE tracking_events ADD KEY ix_tracking_campaign_lead (tenant_id,campaign_id,lead_id,event_type)'); }
            catch(PDOException $e) { if((int)($e->errorInfo[1]??0)!==1061) throw $e; }
        }
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (12)');
    }
    if($version<13) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS radar_signals (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, hotel_id BIGINT UNSIGNED NOT NULL,
          city_name VARCHAR(120) NOT NULL, state CHAR(2) NOT NULL, scope VARCHAR(16) NOT NULL, kind VARCHAR(16) NOT NULL,
          topic VARCHAR(32) NOT NULL DEFAULT 'other', title VARCHAR(180) NOT NULL, source_url VARCHAR(500) NOT NULL,
          source_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, source_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
          source_snippet TEXT NULL, source_changed_at DATETIME NULL,
          published_on DATE NULL, starts_on DATE NULL, ends_on DATE NULL, impact_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
          impact_reason VARCHAR(500) NULL, review_status VARCHAR(16) NOT NULL DEFAULT 'needs_review',
          reviewed_at DATETIME NULL, first_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_seen_at DATETIME NULL,
          UNIQUE KEY uq_radar_source (tenant_id,hotel_id,source_hash), KEY ix_radar_review (tenant_id,review_status,starts_on),
          FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE, FOREIGN KEY (hotel_id) REFERENCES hotels(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS radar_discovery_jobs (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, hotel_id BIGINT UNSIGNED NOT NULL,
          city_name VARCHAR(120) NOT NULL, state CHAR(2) NOT NULL, scope VARCHAR(16) NOT NULL, kind VARCHAR(16) NOT NULL,
          topic_index SMALLINT UNSIGNED NOT NULL DEFAULT 0, enabled TINYINT(1) NOT NULL DEFAULT 1,
          next_run_at DATETIME NOT NULL, claimed_at DATETIME NULL, last_success_at DATETIME NULL, manual_requested TINYINT(1) NOT NULL DEFAULT 0,
          last_error VARCHAR(300) NULL, attempts INT UNSIGNED NOT NULL DEFAULT 0,
          UNIQUE KEY uq_radar_job (tenant_id,hotel_id,city_name,state,scope,kind),
          KEY ix_radar_due (enabled,next_run_at), FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
          FOREIGN KEY (hotel_id) REFERENCES hotels(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS radar_discovery_settings (
          tenant_id BIGINT UNSIGNED PRIMARY KEY, enabled TINYINT(1) NOT NULL DEFAULT 0,
          max_cities SMALLINT UNSIGNED NOT NULL DEFAULT 10, planned_at DATETIME NULL, last_error VARCHAR(300) NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='opportunities' AND column_name='radar_signal_id'");
        if(!(int)$q->fetchColumn()) {
            try { $pdo->exec('ALTER TABLE opportunities ADD COLUMN radar_signal_id BIGINT UNSIGNED NULL'); }
            catch(PDOException $e) { if((int)($e->errorInfo[1]??0)!==1060) throw $e; }
        }
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (13)');
    }
    if($version<14) {
        require_once __DIR__.'/ai_migrations.php';
        migrate_ai_campaigns($pdo);
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (14)');
    }
    if($version<15) {
        foreach([['occasion_scope',"VARCHAR(20) NOT NULL DEFAULT 'unknown'"],['occasion_city','VARCHAR(120) NULL'],
            ['occasion_state','CHAR(2) NULL'],['occasion_category','VARCHAR(32) NULL']] as [$column,$definition]) {
            $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='opportunities' AND column_name=?");
            $q->execute([$column]);
            if(!(int)$q->fetchColumn()) {
                try { $pdo->exec("ALTER TABLE opportunities ADD COLUMN $column $definition"); }
                catch(PDOException $e) { if((int)($e->errorInfo[1]??0)!==1060) throw $e; }
            }
        }
        // Only backfill scope when an original record identifies it unambiguously.
        $pdo->exec("UPDATE opportunities o JOIN radar_signals r ON r.id=o.radar_signal_id AND r.tenant_id=o.tenant_id
            SET o.occasion_scope=r.scope,o.occasion_city=r.city_name,o.occasion_state=r.state,o.occasion_category=CONCAT('signal_',r.kind)
            WHERE o.occasion_scope='unknown'");
        $pdo->exec("UPDATE opportunities o JOIN events e ON e.id=o.event_id AND e.tenant_id=o.tenant_id
            JOIN hotels h ON h.id=o.hotel_id AND h.tenant_id=o.tenant_id
            SET o.occasion_scope=CASE WHEN e.category='municipal' THEN 'origin' WHEN e.category='national' THEN 'national'
                WHEN e.category='hotel' AND e.city_name=h.city AND e.state=h.state THEN 'destination' ELSE 'unknown' END,
                o.occasion_city=IF(e.category IN ('municipal','hotel'),e.city_name,NULL),
                o.occasion_state=IF(e.category IN ('municipal','hotel'),e.state,NULL),o.occasion_category=e.category
            WHERE o.occasion_scope='unknown' AND e.category IN ('municipal','national','hotel')");
        $pdo->exec("UPDATE opportunities SET occasion_scope='seasonal',occasion_category='hotel'
            WHERE occasion_scope='unknown' AND event_id IS NULL AND radar_signal_id IS NULL
            AND event_name IN ('Carnaval','Sexta-feira Santa','Páscoa','Corpus Christi','Dia das Mães','Dia dos Namorados','Férias de julho','Dia das Crianças','Réveillon')");
        $pdo->exec('INSERT IGNORE INTO schema_migrations(version) VALUES (15)');
    }
}
function h(?string $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function current_user(): ?array { return $_SESSION['user'] ?? null; }
function tenant_id(): int { return (int)(current_user()['tenant_id'] ?? 0); }
function role_label(string $role): string { return ['owner'=>'Proprietário','manager'=>'Gestor','marketer'=>'Marketing','sales'=>'Reservas','viewer'=>'Leitura'][$role]??'Usuário'; }
function role_allows_action(string $role,string $action): bool {
    if($action==='change_password') return true;
    if($role==='owner') return true;
    if($action==='save_gateway_monitor') return $role==='manager';
    if($action==='ai_settings' || $action==='ai_brand_upload') return $role==='manager';
    if(in_array($action,['ai_create','ai_save','ai_refresh','ai_include','ai_art','ai_art_upload','ai_retry','ai_refine','ai_approve','ai_activate','ai_pause','ai_costs','ai_analysis','ai_task_done'],true))
        return in_array($role,['manager','marketer'],true);
    $radarActions=['save_radar_discovery','request_radar_discovery','review_radar_signal','add_radar_signal'];
    if(in_array($action,$radarActions,true)) return in_array($role,['manager','marketer'],true);
    $permissions=['manager'=>['save_hotel','add_city','discover_cities','generate_opportunities','discover_holidays','queue_holiday_search','verify_event','add_event','import_events','save_automation','save_lead','update_lead','update_lead_origin','unsubscribe_lead','save_booking','save_landing','save_campaign','send_campaign','save_settings','ai_copy'],
      'marketer'=>['generate_opportunities','discover_holidays','queue_holiday_search','verify_event','add_event','import_events','save_lead','update_lead','update_lead_origin','unsubscribe_lead','save_landing','save_campaign','send_campaign','ai_copy'],
      'sales'=>['save_lead','update_lead','update_lead_origin','unsubscribe_lead','save_booking'],'viewer'=>[]];
    return in_array($action,$permissions[$role]??[],true);
}
function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function verify_csrf(): void { if (!hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) { http_response_code(419); exit('Sessão expirada. Recarregue a página e tente novamente.'); } }
function flash(string $message, string $type='ok'): void { $_SESSION['flash'] = [$message,$type]; }
function redirect(string $url): never { header('Location: ' . $url); exit; }
function setting_get(int $tenant, string $key, string $fallback=''): string { $q=db()->prepare('SELECT setting_value FROM settings WHERE tenant_id=? AND setting_key=?'); $q->execute([$tenant,$key]); $value=$q->fetchColumn(); return $value===false||$value===''?$fallback:(string)$value; }
function setting_put(int $tenant, string $key, string $value): void { $q=db()->prepare('INSERT INTO settings(tenant_id,setting_key,setting_value) VALUES(?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)'); $q->execute([$tenant,$key,$value]); }
function app_key_ready(): bool { $key=envv('APP_KEY'); return strlen($key)>=32 && !str_contains(strtolower($key),'replace') && !str_contains(strtolower($key),'change-this'); }
function secret_encrypt(string $value): string { if(!app_key_ready()) throw new RuntimeException('Defina APP_KEY com pelo menos 32 caracteres aleatórios antes de salvar credenciais.'); $key=hash('sha256',envv('APP_KEY'),true); $iv=random_bytes(12); $tag=''; $data=openssl_encrypt($value,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag); if($data===false) throw new RuntimeException('Não foi possível cifrar a credencial.'); return base64_encode($iv.$tag.$data); }
function secret_decrypt(string $value): string { if ($value===''||!app_key_ready()) return ''; $raw=base64_decode($value,true); if ($raw===false || strlen($raw)<28) return ''; $key=hash('sha256',envv('APP_KEY'),true); return (string)openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16)); }
function activity(string $kind, int $id, string $action, array $details=[]): void {
    $user=current_user(); $tenant=(int)($user['tenant_id']??0); if(!$tenant) return;
    $q=db()->prepare('INSERT INTO activity_log(tenant_id,user_id,entity_type,entity_id,action,details) VALUES(?,?,?,?,?,?)');
    $q->execute([$tenant,$user['id']??null,$kind,$id?:null,$action,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
}
function track_event(int $tenant,string $page,string $type,?int $leadId=null,?int $campaignId=null): void {
    if(!$tenant) return; $ref=(string)($_SERVER['HTTP_REFERER']??''); $host=$ref!==''?parse_url($ref,PHP_URL_HOST):null;
    $q=db()->prepare('INSERT INTO tracking_events(tenant_id,page_slug,lead_id,campaign_id,event_type,utm_source,utm_medium,utm_campaign,referrer_host) VALUES(?,?,?,?,?,?,?,?,?)');
    $q->execute([$tenant,$page?:null,$leadId,$campaignId,$type,substr((string)($_GET['utm_source']??''),0,160)?:null,substr((string)($_GET['utm_medium']??''),0,160)?:null,substr((string)($_GET['utm_campaign']??''),0,160)?:null,$host?substr((string)$host,0,190):null]);
}

if (PHP_SAPI !== 'cli' && !defined('PUBLISTATION_WORKER_REQUEST') && session_status() !== PHP_SESSION_ACTIVE) {
    session_name('publistation_session');
    session_set_cookie_params(['httponly'=>true,'secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off'),'samesite'=>'Lax','path'=>'/']);
    session_start();
}
if (envv('APP_DEBUG','0') === '1') { ini_set('display_errors','1'); error_reporting(E_ALL); }
