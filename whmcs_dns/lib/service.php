<?php
/**
 * DNS Pro - camada de provisionamento compartilhada entre o addon whmcs_dns
 * e o modulo de servidor dnspro.
 *
 * Nao depende de nada especifico de provedor: monta o config a partir das
 * configuracoes do addon e usa o Cardo (namingo/plexdns) para criar/apagar zona.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

function whmcs_dnspro_settings(): array
{
    $out = [];
    foreach (Capsule::table('tbladdonmodules')->where('module', 'whmcs_dns')->get() as $row) {
        $out[(string) $row->setting] = $row->value;
    }
    return $out;
}

function whmcs_dnspro_provider_config(array $settings, string $domain): array
{
    return [
        'domain_name' => $domain,
        'provider' => (string) ($settings['provider'] ?? ''),
        'apikey' => (string) ($settings['apikey'] ?? ''),
        'ns1' => (string) ($settings['ns1'] ?? ''),
        'ns2' => (string) ($settings['ns2'] ?? ''),
        'soa_email' => (string) ($settings['soa_email'] ?? ''),
        'cloudns_auth_id' => (string) ($settings['cloudns_auth_id'] ?? ''),
        'cloudns_auth_password' => (string) ($settings['cloudns_auth_password'] ?? ''),
        'project_id' => (string) ($settings['scaleway_project_id'] ?? ''),
        'parent_domain' => (string) ($settings['scaleway_parent_domain'] ?? ''),
        'sharing_id' => (string) ($settings['gandi_sharing_id'] ?? ''),
        'auth_scheme' => (string) ($settings['gandi_auth_scheme'] ?? 'Bearer'),
        'serverid' => (int) ($settings['anycast_server_id'] ?? 0),
    ];
}

function whmcs_dnspro_cardo()
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (file_exists($autoload)) {
        require_once $autoload;
    }
    return new \Namingo\Cardo\DNS\Service(Capsule::connection()->getPdo());
}

/**
 * Cria a zona e tenta apontar o dominio para os nameservers do DNS Pro.
 * Retorna ['ok'=>bool, 'error'=>string, 'zone_id'=>int|null, 'ns_ok'=>bool].
 */
function whmcs_dnspro_create_zone(string $domain, int $clientId, int $serviceId = 0): array
{
    $domain = strtolower(trim($domain));
    if ($domain === '') {
        return ['ok' => false, 'error' => 'dominio vazio', 'zone_id' => null, 'ns_ok' => false];
    }

    // Guarda de posse: so provisiona dominio que pertence ao cliente.
    $domainRow = Capsule::table('tbldomains')
        ->select('id', 'status')
        ->where('userid', $clientId)
        ->where('domain', $domain)
        ->first();
    if (!$domainRow) {
        return ['ok' => false, 'error' => 'dominio nao pertence a esta conta', 'zone_id' => null, 'ns_ok' => false];
    }

    $settings = whmcs_dnspro_settings();
    $config = whmcs_dnspro_provider_config($settings, $domain);

    if ($config['provider'] === '' || $config['apikey'] === '') {
        return ['ok' => false, 'error' => 'provider/apikey nao configurados no addon', 'zone_id' => null, 'ns_ok' => false];
    }

    try {
        $cardo = whmcs_dnspro_cardo();
        $cardo->createDomain([
            'client_id' => $clientId,
            'config' => json_encode($config, JSON_UNESCAPED_SLASHES),
        ]);
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'zone_id' => null, 'ns_ok' => false];
    }

    $zone = Capsule::table('zones')->where('domain_name', $domain)->first();
    if (!$zone) {
        return ['ok' => false, 'error' => 'zona nao encontrada no banco apos criar', 'zone_id' => null, 'ns_ok' => false];
    }

    $stateRow = [
        'mode' => 'dnspro',
        'status' => 'active',
        'service_id' => $serviceId ?: null,
        'zone_id' => (int) $zone->id,
        'last_ns' => json_encode(array_values(array_filter([$config['ns1'], $config['ns2']])), JSON_UNESCAPED_SLASHES),
        'last_error' => null,
    ];
    if ($domainRow) {
        $stateRow['domain_id'] = (int) $domainRow->id;
        $stateRow['client_id'] = $clientId;
        Capsule::table('mod_whmcs_dns_domain_state')->updateOrInsert(
            ['domain_id' => (int) $domainRow->id],
            $stateRow
        );
    }

    $nsOk = false;
    if ($domainRow && (string) $domainRow->status === 'Active' && $config['ns1'] !== '' && $config['ns2'] !== '') {
        try {
            $res = localAPI('DomainUpdateNameservers', [
                'domainid' => (int) $domainRow->id,
                'ns1' => $config['ns1'],
                'ns2' => $config['ns2'],
            ]);
            $nsOk = (($res['result'] ?? '') === 'success');
            if (!$nsOk) {
                Capsule::table('mod_whmcs_dns_domain_state')
                    ->where('domain_id', (int) $domainRow->id)
                    ->update(['last_error' => mb_substr((string) ($res['error'] ?? $res['message'] ?? 'falha ao aplicar NS'), 0, 250)]);
            }
        } catch (\Throwable $e) {
            $nsOk = false;
        }
    }

    logActivity("WHMCS-DNS Pro: zona criada dominio={$domain} cliente={$clientId} servico={$serviceId} ns_aplicado=" . ($nsOk ? 'sim' : 'nao'));

    return ['ok' => true, 'error' => '', 'zone_id' => (int) $zone->id, 'ns_ok' => $nsOk];
}

/**
 * Remove a zona (local + provedor) de um dominio.
 */
function whmcs_dnspro_delete_zone(string $domain, int $clientId): array
{
    $domain = strtolower(trim($domain));
    $zone = Capsule::table('zones')->where('domain_name', $domain)->where('client_id', $clientId)->first();
    if (!$zone) {
        return ['ok' => true, 'error' => 'zona ja inexistente'];
    }

    $settings = whmcs_dnspro_settings();
    $config = whmcs_dnspro_provider_config($settings, $domain);

    try {
        $cardo = whmcs_dnspro_cardo();
        $cardo->deleteDomain(['config' => json_encode($config, JSON_UNESCAPED_SLASHES)]);
    } catch (\Throwable $e) {
        // segue removendo o mapeamento local, mas registra o erro
        logActivity("WHMCS-DNS Pro: falha ao apagar zona remota dominio={$domain}: " . mb_substr($e->getMessage(), 0, 200));
    }

    Capsule::table('records')->where('domain_id', $zone->id)->delete();
    Capsule::table('zones')->where('id', $zone->id)->delete();
    logActivity("WHMCS-DNS Pro: zona apagada dominio={$domain} cliente={$clientId}");

    return ['ok' => true, 'error' => ''];
}

/**
 * Status real do servico DNS Pro do dominio.
 * O status do servico WHMCS (tblhosting) manda sobre o estado gravado.
 * Retorna ['allowed'=>bool, 'status'=>string, 'service_id'=>int].
 */
function whmcs_dnspro_service_state(string $domain, int $clientId): array
{
    $domain = strtolower(trim($domain));
    $domainRow = Capsule::table('tbldomains')
        ->select('id')
        ->where('userid', $clientId)
        ->where('domain', $domain)
        ->first();
    if (!$domainRow) {
        return ['allowed' => false, 'status' => 'unknown', 'service_id' => 0];
    }

    $state = Capsule::table('mod_whmcs_dns_domain_state')
        ->where('domain_id', (int) $domainRow->id)
        ->first();
    if (!$state) {
        return ['allowed' => true, 'status' => 'active', 'service_id' => 0];
    }

    $status = strtolower((string) $state->status);
    $serviceId = (int) ($state->service_id ?? 0);
    if ($serviceId > 0) {
        $svc = Capsule::table('tblhosting')->select('domainstatus')->where('id', $serviceId)->first();
        if ($svc) {
            $map = [
                'active' => 'active',
                'suspended' => 'suspended',
                'terminated' => 'terminated',
                'cancelled' => 'cancelled',
                'fraud' => 'fraud',
                'pending' => 'pending',
            ];
            $status = $map[strtolower((string) $svc->domainstatus)] ?? $status;
        }
    }

    $blocked = in_array($status, ['pending', 'suspended', 'terminated', 'cancelled', 'fraud'], true);
    return ['allowed' => !$blocked, 'status' => $status ?: 'active', 'service_id' => $serviceId];
}

function whmcs_dnspro_set_state(string $domain, int $clientId, string $status): void
{
    $domain = strtolower(trim($domain));
    $row = Capsule::table('tbldomains')->select('id')->where('userid', $clientId)->where('domain', $domain)->first();
    if ($row) {
        Capsule::table('mod_whmcs_dns_domain_state')
            ->where('domain_id', (int) $row->id)
            ->update(['status' => $status]);
    }
}

/* -------------------------------------------------------------------------
 * Suspensao/terminacao com snapshot e restauracao de zona.
 * Fluxo: snapshot JSON lossless -> apagar zona; reativar -> recriar + restaurar.
 * ---------------------------------------------------------------------- */

function whmcs_dnspro_backup_table(): string
{
    return 'mod_whmcs_dns_zone_backup';
}

function whmcs_dnspro_ensure_backup_table(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    Capsule::statement("CREATE TABLE IF NOT EXISTS " . whmcs_dnspro_backup_table() . " (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        domain VARCHAR(191) NOT NULL,
        client_id INT UNSIGNED NOT NULL DEFAULT 0,
        service_id INT UNSIGNED NOT NULL DEFAULT 0,
        zone_id INT UNSIGNED NOT NULL DEFAULT 0,
        provider VARCHAR(32) NOT NULL DEFAULT '',
        records_json LONGTEXT NULL,
        records_count INT UNSIGNED NOT NULL DEFAULT 0,
        reason VARCHAR(24) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        purge_after DATETIME NULL,
        restored_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY idx_domain (domain),
        KEY idx_client (client_id),
        KEY idx_purge (purge_after)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function whmcs_dnspro_backup_retention_days(): int
{
    $settings = whmcs_dnspro_settings();
    $days = (int) ($settings['backup_retention_days'] ?? 0);
    return $days > 0 ? $days : 180;
}

function whmcs_dnspro_provider(array $config)
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (file_exists($autoload)) {
        require_once $autoload;
    }
    $class = '\\Namingo\\Cardo\\DNS\\Providers\\' . (string) ($config['provider'] ?? 'Bunny');
    if (!class_exists($class)) {
        throw new \RuntimeException('Provider DNS desconhecido: ' . (string) ($config['provider'] ?? ''));
    }
    return new $class($config);
}

/**
 * Snapshot da zona em JSON. Fonte primaria: provider; fallback: tabela records.
 * Retorna ['ok'=>bool,'id'=>int,'records'=>int,'error'=>string].
 */
function whmcs_dnspro_snapshot_zone(string $domain, int $clientId, int $serviceId, string $reason): array
{
    whmcs_dnspro_ensure_backup_table();
    $domain = strtolower(trim($domain));
    if ($domain === '') {
        return ['ok' => false, 'id' => 0, 'records' => 0, 'error' => 'dominio vazio'];
    }

    $settings = whmcs_dnspro_settings();
    $config = whmcs_dnspro_provider_config($settings, $domain);
    $zone = Capsule::table('zones')->where('domain_name', $domain)->first();

    // IDs reais da API Bunny (TYPE_MAP do provider): A=0, AAAA=1, CNAME=2, TXT=3, MX=4.
    $typeNames = [
        0 => 'A', 1 => 'AAAA', 2 => 'CNAME', 3 => 'TXT', 4 => 'MX', 5 => 'RDR', 8 => 'SRV',
        9 => 'CAA', 10 => 'PTR', 12 => 'NS', 13 => 'SVCB', 14 => 'HTTPS', 15 => 'TLSA',
    ];
    $records = [];
    $source = 'provider';
    $readOk = false;

    try {
        $provider = whmcs_dnspro_provider($config);
        // getDomain devolve os registros crus (Type/Value/Weight/Port/Flags/Tag),
        // diferente de retrieveAllRRsets que normaliza e perde flags/tag do CAA.
        $zoneRaw = $provider->getDomain($domain);
        $raw = is_array($zoneRaw) ? ($zoneRaw['Records'] ?? []) : [];
        foreach ((array) $raw as $r) {
            if (!is_array($r) || !isset($r['Type'])) {
                continue;
            }
            $type = $typeNames[(int) $r['Type']] ?? null;
            if ($type === null) {
                continue;
            }
            $records[] = [
                'type' => $type,
                'name' => (string) ($r['Name'] ?? ''),
                'value' => (string) ($r['Value'] ?? ''),
                'ttl' => (int) ($r['Ttl'] ?? 300),
                'priority' => (int) ($r['Priority'] ?? 0),
                'weight' => (int) ($r['Weight'] ?? 0),
                'port' => (int) ($r['Port'] ?? 0),
                'flags' => (int) ($r['Flags'] ?? 0),
                'tag' => (string) ($r['Tag'] ?? ''),
            ];
        }
        $readOk = true;
    } catch (\Throwable $e) {
        $source = 'database';
        $records = [];
        if ($zone) {
            foreach (Capsule::table('records')->where('domain_id', (int) $zone->id)->get() as $row) {
                $type = (string) $row->type;
                $value = (string) $row->value;
                $weight = 0;
                $port = 0;
                $flags = 0;
                $tag = '';
                if ($type === 'SRV' && preg_match('/^(\d+)\s+(\d+)\s+(\S+)$/', trim($value), $m)) {
                    $weight = (int) $m[1];
                    $port = (int) $m[2];
                    $value = $m[3];
                } elseif ($type === 'CAA' && preg_match('/^(\d+)\s+(\S+)\s+(.+)$/', trim($value), $m)) {
                    $flags = (int) $m[1];
                    $tag = strtolower($m[2]);
                    $value = $m[3];
                }
                $records[] = [
                    'type' => $type,
                    'name' => (string) $row->host,
                    'value' => $value,
                    'ttl' => (int) ($row->ttl ?: 300),
                    'priority' => (int) ($row->priority ?? 0),
                    'weight' => $weight,
                    'port' => $port,
                    'flags' => $flags,
                    'tag' => $tag,
                ];
            }
        }
    }

    if ($records === [] && $zone && !$readOk) {
        return ['ok' => false, 'id' => 0, 'records' => 0, 'error' => 'zona sem registros legiveis; abortando para nao perder dados'];
    }

    $now = date('Y-m-d H:i:s');
    $id = Capsule::table(whmcs_dnspro_backup_table())->insertGetId([
        'domain' => $domain,
        'client_id' => $clientId,
        'service_id' => $serviceId,
        'zone_id' => $zone ? (int) $zone->id : 0,
        'provider' => (string) ($config['provider'] ?? ''),
        'records_json' => json_encode(['source' => $source, 'records' => $records], JSON_UNESCAPED_SLASHES),
        'records_count' => count($records),
        'reason' => $reason,
        'created_at' => $now,
        'purge_after' => date('Y-m-d H:i:s', strtotime('+' . whmcs_dnspro_backup_retention_days() . ' days')),
    ]);

    logActivity("WHMCS-DNS Pro: snapshot dominio={$domain} cliente={$clientId} servico={$serviceId} motivo={$reason} registros=" . count($records) . " fonte={$source}");

    return ['ok' => true, 'id' => (int) $id, 'records' => count($records), 'error' => ''];
}

/**
 * Restaura a zona a partir do snapshot mais recente (mesmo dominio + cliente).
 * Idempotente: pula registros que ja existem no provider.
 */
function whmcs_dnspro_restore_zone(string $domain, int $clientId): array
{
    whmcs_dnspro_ensure_backup_table();
    $domain = strtolower(trim($domain));

    $backup = Capsule::table(whmcs_dnspro_backup_table())
        ->where('domain', $domain)
        ->where('client_id', $clientId)
        ->whereNull('restored_at')
        ->orderBy('id', 'desc')
        ->first();
    if (!$backup) {
        return ['ok' => false, 'restored' => 0, 'error' => 'sem backup para restaurar'];
    }

    $payload = json_decode((string) $backup->records_json, true);
    $records = is_array($payload) ? ($payload['records'] ?? []) : [];
    if (!is_array($payload)) {
        return ['ok' => false, 'restored' => 0, 'error' => 'backup ilegivel'];
    }

    $settings = whmcs_dnspro_settings();
    $config = whmcs_dnspro_provider_config($settings, $domain);
    $cardo = whmcs_dnspro_cardo();

    // Garante zona (provider + tabela zones)
    $zone = Capsule::table('zones')->where('domain_name', $domain)->first();
    if (!$zone) {
        try {
            $cardo->createDomain([
                'client_id' => $clientId,
                'config' => json_encode($config, JSON_UNESCAPED_SLASHES),
            ]);
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'already') === false) {
                return ['ok' => false, 'restored' => 0, 'error' => 'falha ao criar zona: ' . mb_substr($e->getMessage(), 0, 200)];
            }
        }
        $zone = Capsule::table('zones')->where('domain_name', $domain)->first();
        if (!$zone) {
            return ['ok' => false, 'restored' => 0, 'error' => 'zona nao encontrada apos criar'];
        }
    }

    // Idempotencia: nomes/tipos/valores ja presentes (registros crus)
    $existing = [];
    try {
        $provider = whmcs_dnspro_provider($config);
        $zoneRaw = $provider->getDomain($domain);
        foreach ((array) (is_array($zoneRaw) ? ($zoneRaw['Records'] ?? []) : []) as $r) {
            if (is_array($r)) {
                $existing[(string) ($r['Name'] ?? '') . '|' . ((int) ($r['Type'] ?? 0)) . '|' . (string) ($r['Value'] ?? '')] = true;
            }
        }
    } catch (\Throwable $e) {
        $existing = [];
    }

    set_time_limit(0);
    @ini_set('max_execution_time', '0');

    $recTypeId = ['A' => 0, 'AAAA' => 1, 'CNAME' => 2, 'TXT' => 3, 'MX' => 4, 'RDR' => 5, 'SRV' => 8, 'CAA' => 9, 'PTR' => 10, 'NS' => 12, 'SVCB' => 13, 'HTTPS' => 14, 'TLSA' => 15];
    $restored = 0;
    $failed = 0;
    foreach ($records as $rec) {
        $type = strtoupper((string) ($rec['type'] ?? ''));
        if ($type === '') {
            continue;
        }
        $key = (string) ($rec['name'] ?? '') . '|' . ((int) ($recTypeId[$type] ?? 0)) . '|' . (string) ($rec['value'] ?? '');
        if (isset($existing[$key])) {
            continue;
        }
        $data = array_merge($config, [
            'record_name' => (string) ($rec['name'] ?? ''),
            'record_type' => $type,
            'record_value' => (string) ($rec['value'] ?? ''),
            'record_ttl' => (int) ($rec['ttl'] ?? 300),
            'record_priority' => in_array($type, ['MX', 'SRV'], true) ? (int) ($rec['priority'] ?? 0) : null,
        ]);
        if ($type === 'SRV') {
            $data['record_weight'] = (int) ($rec['weight'] ?? 0);
            $data['record_port'] = (int) ($rec['port'] ?? 0);
        }
        if ($type === 'CAA') {
            $data['record_flags'] = (int) ($rec['flags'] ?? 0);
            $data['record_tag'] = (string) ($rec['tag'] ?? '');
        }
        try {
            $cardo->addRecord($data);
            $restored++;
        } catch (\Throwable $e) {
            $failed++;
            logActivity("WHMCS-DNS Pro: falha ao restaurar registro dominio={$domain} tipo={$type} host=" . (string) ($rec['name'] ?? '') . ': ' . mb_substr($e->getMessage(), 0, 200));
        }
    }

    Capsule::table(whmcs_dnspro_backup_table())->where('id', (int) $backup->id)->update(['restored_at' => date('Y-m-d H:i:s')]);
    logActivity("WHMCS-DNS Pro: zona restaurada dominio={$domain} cliente={$clientId} restaurados={$restored} falhas={$failed}");

    return ['ok' => $failed === 0, 'restored' => $restored, 'failed' => $failed, 'error' => $failed ? 'alguns registros falharam' : ''];
}

/**
 * Apaga a zona no provider e no banco. Falha do provider aborta (nao deixa lixo).
 */
function whmcs_dnspro_delete_zone_strict(string $domain, int $clientId): array
{
    $domain = strtolower(trim($domain));
    $zone = Capsule::table('zones')->where('domain_name', $domain)->where('client_id', $clientId)->first();
    if (!$zone) {
        return ['ok' => true, 'error' => ''];
    }
    $settings = whmcs_dnspro_settings();
    $config = whmcs_dnspro_provider_config($settings, $domain);
    try {
        $cardo = whmcs_dnspro_cardo();
        $cardo->deleteDomain(['config' => json_encode($config, JSON_UNESCAPED_SLASHES)]);
    } catch (\Throwable $e) {
        logActivity("WHMCS-DNS Pro: falha ao apagar zona dominio={$domain}: " . mb_substr($e->getMessage(), 0, 200));
        return ['ok' => false, 'error' => 'falha ao apagar zona no provider: ' . mb_substr($e->getMessage(), 0, 160)];
    }
    Capsule::table('records')->where('domain_id', (int) $zone->id)->delete();
    Capsule::table('zones')->where('id', (int) $zone->id)->delete();
    logActivity("WHMCS-DNS Pro: zona apagada dominio={$domain} cliente={$clientId}");
    return ['ok' => true, 'error' => ''];
}

/**
 * Expurgo de backups vencidos. Retorna quantidade removida.
 */
function whmcs_dnspro_purge_backups(int $limit = 500): int
{
    whmcs_dnspro_ensure_backup_table();
    $total = 0;
    do {
        $ids = Capsule::table(whmcs_dnspro_backup_table())
            ->whereNotNull('purge_after')
            ->where('purge_after', '<', date('Y-m-d H:i:s'))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();
        if ($ids === []) {
            break;
        }
        Capsule::table(whmcs_dnspro_backup_table())->whereIn('id', $ids)->delete();
        $total += count($ids);
    } while (count($ids) === $limit);

    if ($total > 0) {
        logActivity("WHMCS-DNS Pro: expurgo de backups concluido removidos={$total}");
    }
    return $total;
}
