<?php
/**
 * DNS Manager (client area) - API JSON, validacao por tipo, export/import.
 * Fase 1: A, AAAA, CNAME, TXT, MX. SRV/CAA ficam mapeados para a proxima fase
 * (exigem colunas weight/port/flags/tag em records).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

function whmcs_dns_manager_json(array $payload): void
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Mensagem curta para servico suspenso/encerrado.
 */
function whmcs_dns_manager_suspended_message(string $status): string
{
    $map = [
        'pending' => 'pendente',
        'suspended' => 'suspenso',
        'terminated' => 'encerrado',
        'cancelled' => 'cancelado',
        'fraud' => 'bloqueado',
    ];
    $label = $map[strtolower($status)] ?? 'indisponivel';
    return 'Servico DNS Pro ' . $label . '. Regularize para gerenciar os registros.';
}

function whmcs_dns_manager_types(): array
{
    // Tipos suportados pelo provider Bunny e validados em homolog (2026-11-27).
    // SVCB/HTTPS: Bunny rejeitou o formato de valor atual (HTTP 400), ficam fora.
    return ['A', 'AAAA', 'CNAME', 'TXT', 'MX', 'SRV', 'CAA', 'NS', 'PTR', 'RDR', 'TLSA'];
}

/**
 * Desmembra o valor canonico gravado no banco para edicao na UI.
 * SRV  -> "weight port target" (+ priority na coluna propria)
 * CAA  -> "flags tag value"
 */
function whmcs_dns_manager_decode(string $type, string $value, $priority): array
{
    $out = ['value' => $value, 'priority' => $priority !== null ? (int) $priority : null];
    if ($type === 'SRV') {
        if (preg_match('/^(\d+)\s+(\d+)\s+(\S+)$/', trim($value), $m)) {
            $out['weight'] = (int) $m[1];
            $out['port'] = (int) $m[2];
            $out['value'] = $m[3];
        }
    } elseif ($type === 'CAA') {
        if (preg_match('/^(\d+)\s+(\S+)\s+(.+)$/', trim($value), $m)) {
            $out['flags'] = (int) $m[1];
            $out['tag'] = strtolower($m[2]);
            $out['value'] = $m[3];
        }
    }
    return $out;
}

function whmcs_dns_manager_hostname_ok(string $h): bool
{
    return (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $h);
}

/**
 * Campos extras do formulario (SRV/CAA).
 */
function whmcs_dns_manager_extra_from_post(): array
{
    return [
        'weight' => $_POST['weight'] ?? 0,
        'port' => $_POST['port'] ?? 0,
        'flags' => $_POST['flags'] ?? 0,
        'tag' => $_POST['tag'] ?? '',
    ];
}

/**
 * Traduz o array validado para as chaves que o Cardo espera.
 */
function whmcs_dns_manager_card_data(array $data): array
{
    $out = [
        'record_name' => $data['name'],
        'record_type' => $data['type'],
        'record_value' => $data['value'],
        'record_ttl' => $data['ttl'],
        'record_priority' => $data['priority'],
    ];
    if (isset($data['weight'])) {
        $out['record_weight'] = (int) $data['weight'];
        $out['record_port'] = (int) $data['port'];
    }
    if (isset($data['flags'])) {
        $out['record_flags'] = (int) $data['flags'];
        $out['record_tag'] = (string) $data['tag'];
    }
    return $out;
}

function whmcs_dns_manager_normalize_name(string $name, string $domain): string
{
    $name = strtolower(trim($name));
    if ($name === '@' || $name === $domain) {
        return '';
    }
    $name = rtrim($name, '.');
    if (str_ends_with($name, '.' . $domain)) {
        $name = substr($name, 0, -strlen($domain) - 1);
    }
    return $name;
}

/**
 * Valida e normaliza os campos por tipo. Retorna [ok, error, data].
 */
function whmcs_dns_manager_validate(string $type, string $name, string $value, int $ttl, $priority, array $extra = []): array
{
    $type = strtoupper(trim($type));
    if (!in_array($type, whmcs_dns_manager_types(), true)) {
        return [false, 'Tipo de registro nao suportado.', []];
    }
    if ($ttl < 60 || $ttl > 86400) {
        return [false, 'TTL deve estar entre 60 e 86400.', []];
    }

    $value = trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
    if ($value === '') {
        return [false, 'Informe o valor do registro.', []];
    }

    if ($type === 'A') {
        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return [false, 'Informe um endereco IPv4 valido.', []];
        }
    } elseif ($type === 'AAAA') {
        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return [false, 'Informe um endereco IPv6 valido.', []];
        }
    } elseif ($type === 'CNAME') {
        $value = rtrim(strtolower($value), '.');
        if (!whmcs_dns_manager_hostname_ok($value)) {
            return [false, 'Informe um destino (hostname) valido para o CNAME.', []];
        }
    } elseif ($type === 'MX') {
        $value = rtrim(strtolower($value), '.');
        if (!whmcs_dns_manager_hostname_ok($value)) {
            return [false, 'Informe um servidor de e-mail (hostname) valido.', []];
        }
        $priority = (int) $priority;
        if ($priority < 0 || $priority > 65535) {
            return [false, 'Prioridade do MX deve estar entre 0 e 65535.', []];
        }
    } elseif ($type === 'TXT') {
        $v = trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
        while (strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') {
            $v = trim(substr($v, 1, -1));
        }
        if ($v === '') {
            return [false, 'Informe o valor do registro.', []];
        }
        $value = '"' . str_replace('"', '\\"', $v) . '"';
    } elseif ($type === 'SRV') {
        if (!preg_match('/^_[a-z0-9-]+\._(tcp|udp|tls)(\..+)?$/i', $name)) {
            return [false, 'O nome do SRV deve seguir o formato _servico._protocolo (ex.: _sip._tcp).', []];
        }
        $value = rtrim(strtolower($value), '.');
        if (!whmcs_dns_manager_hostname_ok($value)) {
            return [false, 'Informe o destino (hostname) valido para o SRV.', []];
        }
        $priority = (int) $priority;
        $weight = (int) ($extra['weight'] ?? 0);
        $port = (int) ($extra['port'] ?? 0);
        if ($priority < 0 || $priority > 65535) {
            return [false, 'Prioridade do SRV deve estar entre 0 e 65535.', []];
        }
        if ($weight < 0 || $weight > 65535) {
            return [false, 'Peso do SRV deve estar entre 0 e 65535.', []];
        }
        if ($port < 1 || $port > 65535) {
            return [false, 'Porta do SRV deve estar entre 1 e 65535.', []];
        }
    } elseif ($type === 'CAA') {
        $flags = (int) ($extra['flags'] ?? 0);
        $tag = strtolower(trim((string) ($extra['tag'] ?? '')));
        if (!in_array($flags, [0, 128], true)) {
            return [false, 'Flags do CAA deve ser 0 ou 128.', []];
        }
        if (!in_array($tag, ['issue', 'issuewild', 'iodef'], true)) {
            return [false, 'Tag do CAA deve ser issue, issuewild ou iodef.', []];
        }
        if ($tag === 'iodef') {
            if (!preg_match('#^(mailto:[^@\s]+@[^\s]+|https?://\S+)$#i', $value)) {
                return [false, 'Para iodef informe mailto: ou uma URL http(s).', []];
            }
        } else {
            $value = rtrim(strtolower($value), '.');
            if (!whmcs_dns_manager_hostname_ok($value)) {
                return [false, 'Informe a autoridade certificadora (hostname) valida.', []];
            }
        }
    } elseif ($type === 'NS' || $type === 'PTR') {
        $value = rtrim(strtolower($value), '.');
        if (!whmcs_dns_manager_hostname_ok($value)) {
            return [false, 'Informe um hostname valido.', []];
        }
    } elseif ($type === 'RDR') {
        if (!preg_match('#^https?://\S+$#i', $value)) {
            return [false, 'Informe uma URL http(s) valida para o redirecionamento.', []];
        }
    } elseif ($type === 'TLSA') {
        if (!preg_match('/^[0-3]\s+[0-2]\s+[0-2]\s+[0-9a-fA-F]{2,}$/', trim($value))) {
            return [false, 'TLSA no formato "uso seletor tipo hash" (ex.: 3 1 1 abcdef...).', []];
        }
    }

    $data = [
        'type' => $type,
        'name' => $name,
        'value' => $value,
        'ttl' => $ttl,
        'priority' => in_array($type, ['MX', 'SRV'], true) ? (int) $priority : null,
    ];
    if ($type === 'SRV') {
        $data['weight'] = (int) ($extra['weight'] ?? 0);
        $data['port'] = (int) ($extra['port'] ?? 0);
    }
    if ($type === 'CAA') {
        $data['flags'] = (int) ($extra['flags'] ?? 0);
        $data['tag'] = strtolower(trim((string) ($extra['tag'] ?? '')));
    }

    return [true, '', $data];
}

function whmcs_dns_manager_zone(string $domain, int $clientId)
{
    return Capsule::table('zones')->where('domain_name', $domain)->where('client_id', $clientId)->first();
}

function whmcs_dns_manager_card(string $domain)
{
    $vars = [];
    foreach (Capsule::table('tbladdonmodules')->where('module', 'whmcs_dns')->get() as $row) {
        $vars[(string) $row->setting] = $row->value;
    }
    $config = [
        'domain_name' => $domain,
        'provider' => (string) ($vars['provider'] ?? ''),
        'apikey' => (string) ($vars['apikey'] ?? ''),
        'serverid' => (int) ($vars['anycast_server_id'] ?? 0),
        'cloudns_auth_id' => (string) ($vars['cloudns_auth_id'] ?? ''),
        'cloudns_auth_password' => (string) ($vars['cloudns_auth_password'] ?? ''),
        'project_id' => (string) ($vars['scaleway_project_id'] ?? ''),
        'parent_domain' => (string) ($vars['scaleway_parent_domain'] ?? ''),
        'sharing_id' => (string) ($vars['gandi_sharing_id'] ?? ''),
        'auth_scheme' => (string) ($vars['gandi_auth_scheme'] ?? 'Bearer'),
        'soa_email' => (string) ($vars['soa_email'] ?? ''),
        'ns1' => (string) ($vars['ns1'] ?? ''),
        'ns2' => (string) ($vars['ns2'] ?? ''),
    ];
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (file_exists($autoload)) {
        require_once $autoload;
    }
    return new \Namingo\Cardo\DNS\Service(Capsule::connection()->getPdo());
}

function whmcs_dns_manager_rows(int $zoneId): array
{
    $rows = [];
    foreach (Capsule::table('records')->where('domain_id', $zoneId)->orderBy('type')->orderBy('host')->get() as $r) {
        $type = (string) $r->type;
        $decoded = whmcs_dns_manager_decode($type, (string) $r->value, $r->priority);
        $rows[] = [
            'id' => (int) $r->id,
            'type' => $type,
            'host' => (string) $r->host,
            'value' => (string) $r->value,
            'ttl' => $r->ttl !== null ? (int) $r->ttl : null,
            'priority' => $r->priority !== null ? (int) $r->priority : null,
            'weight' => $decoded['weight'] ?? null,
            'port' => $decoded['port'] ?? null,
            'flags' => $decoded['flags'] ?? null,
            'tag' => $decoded['tag'] ?? null,
            'editValue' => $decoded['value'],
        ];
    }
    return $rows;
}

/**
 * Token CSRF do manager: derivado do segredo do WHMCS + cliente.
 * Estavel entre requisicoes (nao depende de escrita em sessao).
 */
function whmcs_dns_manager_token(): string
{
    $uid = (string) ($_SESSION['uid'] ?? '0');
    $secret = (string) ($GLOBALS['cc_encryption_hash'] ?? '');
    if ($secret === '') {
        $secret = (string) (defined('CC_ENCRYPTION_HASH') ? CC_ENCRYPTION_HASH : 'whmcs-dns-manager');
    }
    return substr(hash_hmac('sha256', 'whmcs-dns-manager|' . $uid, $secret), 0, 40);
}

/**
 * CSRF proprio: devolve JSON em vez da pagina generica do WHMCS.
 */
function whmcs_dns_manager_csrf(): void
{
    $token = (string) ($_POST['token'] ?? '');
    $expected = whmcs_dns_manager_token();
    if ($token === '' || !hash_equals($expected, $token)) {
        whmcs_dns_manager_json(['ok' => false, 'error' => 'Sessao expirada. Recarregue a pagina.']);
    }
}

/**
 * Dispatcher da API JSON do manager.
 */
function whmcs_dns_manager_api(array $vars, int $clientId): void
{
    $action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
    $domain = strtolower(trim((string) ($_POST['domain'] ?? $_GET['domain'] ?? '')));

    $domainRow = Capsule::table('tbldomains')
        ->select('id', 'domain', 'status')
        ->where('userid', $clientId)
        ->where('domain', $domain)
        ->first();
    if (!$domainRow) {
        whmcs_dns_manager_json(['ok' => false, 'error' => 'Dominio nao encontrado na sua conta.']);
    }

    $zone = whmcs_dns_manager_zone($domain, $clientId);
    if (!$zone) {
        whmcs_dns_manager_json(['ok' => false, 'error' => 'DNS nao esta habilitado para este dominio.']);
    }

    if (!function_exists('whmcs_dnspro_service_state')) {
        $serviceLib = __DIR__ . '/service.php';
        if (file_exists($serviceLib)) {
            require_once $serviceLib;
        }
    }
    if (function_exists('whmcs_dnspro_service_state')) {
        $svcState = whmcs_dnspro_service_state($domain, $clientId);
        if (!$svcState['allowed']) {
            whmcs_dns_manager_json([
                'ok' => false,
                'error' => whmcs_dns_manager_suspended_message((string) $svcState['status']),
                'suspended' => true,
            ]);
        }
    }

    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

    if ($action === 'record.list') {
        whmcs_dns_manager_json(['ok' => true, 'records' => whmcs_dns_manager_rows((int) $zone->id)]);
    }

    if ($post) {
        whmcs_dns_manager_csrf();
        if ($action !== 'import.apply' && !whmcs_dns_rate_ok($clientId)) {
            whmcs_dns_manager_json(['ok' => false, 'error' => 'Muitas operacoes em pouco tempo. Aguarde um minuto.']);
        }
    }

    try {
        $cardo = whmcs_dns_manager_card($domain);
        $settings = whmcs_dns_manager_settings();
        if (!function_exists('whmcs_dnspro_provider_config')) {
            $serviceLib = __DIR__ . '/service.php';
            if (file_exists($serviceLib)) {
                require_once $serviceLib;
            }
        }
        $card = function_exists('whmcs_dnspro_provider_config')
            ? whmcs_dnspro_provider_config($settings, $domain)
            : [
                'domain_name' => $domain,
                'provider' => (string) ($settings['provider'] ?? ''),
                'apikey' => (string) ($settings['apikey'] ?? ''),
                'ns1' => (string) ($settings['ns1'] ?? ''),
                'ns2' => (string) ($settings['ns2'] ?? ''),
                'soa_email' => (string) ($settings['soa_email'] ?? ''),
            ];

        if ($action === 'record.add') {
            $type = (string) ($_POST['type'] ?? '');
            $name = whmcs_dns_manager_normalize_name((string) ($_POST['name'] ?? ''), $domain);
            [$ok, $err, $data] = whmcs_dns_manager_validate(
                $type,
                $name,
                (string) ($_POST['value'] ?? ''),
                (int) ($_POST['ttl'] ?? 3600),
                $_POST['priority'] ?? null,
                whmcs_dns_manager_extra_from_post()
            );
            if (!$ok) {
                whmcs_dns_manager_json(['ok' => false, 'error' => $err]);
            }
            $maxRecords = max(0, (int) (whmcs_dns_manager_settings()['max_records_per_zone'] ?? 0));
            if ($maxRecords > 0 && Capsule::table('records')->where('domain_id', $zone->id)->count() >= $maxRecords) {
                whmcs_dns_manager_json(['ok' => false, 'error' => 'Limite de registros desta zona atingido.']);
            }
            $cardo->addRecord(array_merge($card, whmcs_dns_manager_card_data($data)));
            whmcs_dns_audit('add_record', $domain, $clientId, ['tipo' => $data['type'], 'host' => $data['name']]);
            whmcs_dns_manager_json(['ok' => true, 'records' => whmcs_dns_manager_rows((int) $zone->id)]);
        }

        if ($action === 'record.update') {
            $rowId = (int) ($_POST['id'] ?? 0);
            $rec = Capsule::table('records')->where('id', $rowId)->where('domain_id', $zone->id)->first();
            if (!$rec) {
                whmcs_dns_manager_json(['ok' => false, 'error' => 'Registro nao encontrado. Atualize a pagina.']);
            }
            $name = whmcs_dns_manager_normalize_name((string) ($_POST['name'] ?? ''), $domain);
            $oldName = (string) $rec->host;
            [$ok, $err, $data] = whmcs_dns_manager_validate(
                (string) $rec->type,
                $name,
                (string) ($_POST['value'] ?? ''),
                (int) ($_POST['ttl'] ?? 3600),
                $_POST['priority'] ?? $rec->priority,
                whmcs_dns_manager_extra_from_post()
            );
            if (!$ok) {
                whmcs_dns_manager_json(['ok' => false, 'error' => $err]);
            }
            if ($oldName !== (string) $data['name']) {
                // Renomear = criar o novo nome e remover o antigo. O provider
                // (Bunny) ignora o Name no update e o Cardo nao atualiza a
                // coluna host, entao update no lugar deixaria o registro velho
                // no DNS.
                $cardo->addRecord(array_merge($card, whmcs_dns_manager_card_data($data)));
                $cardo->delRecord(array_merge($card, ['record_id' => $rowId]));
            } else {
                $cardo->updateRecord(array_merge($card, whmcs_dns_manager_card_data($data), [
                    'record_id' => $rowId,
                    'old_value' => (string) $rec->value,
                ]));
            }
            whmcs_dns_audit('update_record', $domain, $clientId, ['registro' => $rowId, 'tipo' => $data['type'], 'host' => $data['name']]);
            whmcs_dns_manager_json(['ok' => true, 'records' => whmcs_dns_manager_rows((int) $zone->id)]);
        }

        if ($action === 'record.delete') {
            $rowId = (int) ($_POST['id'] ?? 0);
            $rec = Capsule::table('records')->where('id', $rowId)->where('domain_id', $zone->id)->first();
            if (!$rec) {
                whmcs_dns_manager_json(['ok' => false, 'error' => 'Registro nao encontrado. Atualize a pagina.']);
            }
            $cardo->delRecord(array_merge($card, [
                'record_id' => $rowId,
                'record_name' => (string) $rec->host,
                'record_type' => (string) $rec->type,
                'record_value' => (string) $rec->value,
            ]));
            whmcs_dns_audit('delete_record', $domain, $clientId, ['registro' => $rowId, 'tipo' => (string) $rec->type, 'host' => (string) $rec->host]);
            whmcs_dns_manager_json(['ok' => true, 'records' => whmcs_dns_manager_rows((int) $zone->id)]);
        }

        if ($action === 'import.apply') {
            $rawItems = (string) ($_POST['items'] ?? '[]');
            $items = json_decode($rawItems, true);
            if (!is_array($items) || $items === []) {
                $items = json_decode(html_entity_decode($rawItems, ENT_QUOTES, 'UTF-8'), true);
            }
            if (!is_array($items) || $items === []) {
                whmcs_dns_manager_json(['ok' => false, 'error' => 'Nenhum registro selecionado.']);
            }
            $maxRecords = max(0, (int) (whmcs_dns_manager_settings()['max_records_per_zone'] ?? 100));
            $current = Capsule::table('records')->where('domain_id', $zone->id)->count();
            $results = [];
            $created = 0;
            foreach ($items as $item) {
                if ($maxRecords > 0 && $current + $created >= $maxRecords) {
                    $results[] = ['ok' => false, 'error' => 'Limite de registros atingido', 'item' => $item];
                    continue;
                }
                [$ok, $err, $data] = whmcs_dns_manager_validate(
                    (string) ($item['type'] ?? ''),
                    whmcs_dns_manager_normalize_name((string) ($item['name'] ?? ''), $domain),
                    (string) ($item['value'] ?? ''),
                    (int) ($item['ttl'] ?? 3600),
                    $item['priority'] ?? null
                );
                if (!$ok) {
                    $results[] = ['ok' => false, 'error' => $err, 'item' => $item];
                    continue;
                }
                try {
                    $cardo->addRecord(array_merge($card, whmcs_dns_manager_card_data($data)));
                    $created++;
                    $results[] = ['ok' => true, 'item' => $item];
                } catch (\Throwable $e) {
                    $results[] = ['ok' => false, 'error' => 'Falha ao criar', 'item' => $item];
                }
            }
            whmcs_dns_audit('import_records', $domain, $clientId, ['criados' => $created]);
            whmcs_dns_manager_json(['ok' => true, 'results' => $results, 'created' => $created, 'records' => whmcs_dns_manager_rows((int) $zone->id)]);
        }

        if ($action === 'import.discover') {
            $ns = whmcs_dns_get_domain_ns((int) $domainRow->id);
            $nsList = $ns['ok'] ? array_map('strtolower', $ns['ns']) : [];
            $ours = ['dns1.linknacional.com', 'dns2.linknacional.com'];
            $external = $nsList !== [] && array_diff($nsList, $ours) !== [];
            $records = whmcs_dns_manager_discover($domain);
            if ($records === [] || !$external) {
                whmcs_dns_manager_json(['ok' => false, 'error' => 'Nao foi possivel importar.', 'external' => $external]);
            }
            whmcs_dns_manager_json(['ok' => true, 'records' => $records, 'external' => true]);
        }

        if ($action === 'import.parse') {
            $content = (string) ($_POST['content'] ?? '');
            $parsed = whmcs_dns_manager_parse_zone($content, $domain);
            if ($parsed['records'] === []) {
                whmcs_dns_manager_json(['ok' => false, 'error' => 'Nao foi possivel importar.', 'skipped' => $parsed['skipped']]);
            }
            whmcs_dns_manager_json(['ok' => true, 'records' => $parsed['records'], 'skipped' => $parsed['skipped']]);
        }

        whmcs_dns_manager_json(['ok' => false, 'error' => 'Acao invalida.']);
    } catch (WhmcsDnsUserException $e) {
        whmcs_dns_manager_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (\Throwable $e) {
        logActivity('WHMCS-DNS: erro na API do manager (' . $action . ') dominio=' . $domain . ': ' . mb_substr($e->getMessage(), 0, 300));
        whmcs_dns_manager_json(['ok' => false, 'error' => 'Nao foi possivel concluir a operacao.']);
    }
}

function whmcs_dns_manager_settings(): array
{
    $out = [];
    foreach (Capsule::table('tbladdonmodules')->where('module', 'whmcs_dns')->get() as $row) {
        $out[(string) $row->setting] = $row->value;
    }
    return $out;
}

/**
 * Exporta a zona em formato BIND.
 */
function whmcs_dns_manager_export(string $domain, int $clientId): void
{
    $zone = whmcs_dns_manager_zone($domain, $clientId);
    if (!$zone) {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'DNS nao habilitado para este dominio.';
        exit;
    }
    $rows = whmcs_dns_manager_rows((int) $zone->id);
    $out = ['; Zona ' . $domain . ' exportada em ' . gmdate('Y-m-d H:i:s') . ' UTC', '$TTL 3600'];
    foreach ($rows as $r) {
        $name = $r['host'] === '' ? '@' : $r['host'];
        $value = $r['value'];
        if ($r['type'] === 'MX') {
            $value = (int) $r['priority'] . ' ' . $value;
        }
        $out[] = $name . "\t" . (int) ($r['ttl'] ?: 3600) . "\tIN\t" . $r['type'] . "\t" . $value;
    }
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $domain . '.zone"');
    }
    echo implode("\n", $out) . "\n";
    exit;
}

/**
 * Descoberta limitada via DNS publico (nao enumera a zona inteira).
 */
function whmcs_dns_manager_discover(string $domain): array
{
    $names = ['', 'www', 'mail', 'ftp', 'smtp', 'imap', 'pop', 'webmail', 'cpanel', 'autodiscover', '_dmarc'];
    $found = [];
    $add = function ($type, $name, $value, $priority = null) use (&$found) {
        $key = $name . '|' . $type . '|' . $value;
        if (!isset($found[$key])) {
            $found[$key] = ['type' => $type, 'name' => $name, 'value' => $value, 'ttl' => 3600, 'priority' => $priority];
        }
    };
    foreach ($names as $label) {
        $fqdn = $label === '' ? $domain : $label . '.' . $domain;
        foreach ([DNS_A, DNS_AAAA, DNS_CNAME, DNS_MX, DNS_TXT] as $t) {
            $recs = @dns_get_record($fqdn, $t);
            if (!is_array($recs)) {
                continue;
            }
            foreach ($recs as $rec) {
                if (($rec['host'] ?? '') !== $fqdn) {
                    continue;
                }
                switch ($t) {
                    case DNS_A:
                        $add('A', $label, $rec['ip'] ?? '');
                        break;
                    case DNS_AAAA:
                        $add('AAAA', $label, $rec['ipv6'] ?? '');
                        break;
                    case DNS_CNAME:
                        $add('CNAME', $label, rtrim((string) ($rec['target'] ?? ''), '.'));
                        break;
                    case DNS_MX:
                        $add('MX', $label, rtrim((string) ($rec['target'] ?? ''), '.'), (int) ($rec['pri'] ?? 10));
                        break;
                    case DNS_TXT:
                        $v = (string) ($rec['txt'] ?? '');
                        if ($v !== '') {
                            $add('TXT', $label, '"' . str_replace('"', '\"', $v) . '"');
                        }
                        break;
                }
            }
        }
    }
    return array_values(array_filter($found, static function ($r) {
        return $r['value'] !== '';
    }));
}


/**
 * Parser simples de arquivo de zona BIND. Suporta A, AAAA, CNAME, TXT e MX.
 * Ignora SOA/NS/SRV/CAA e devolve a contagem de ignorados.
 */
function whmcs_dns_manager_parse_zone(string $content, string $domain): array
{
    $content = html_entity_decode($content, ENT_QUOTES, 'UTF-8');
    $records = [];
    $skipped = 0;
    $origin = $domain;
    $defaultTtl = 3600;

    foreach (preg_split('/\r?\n/', $content) as $line) {
        $line = trim(preg_replace('/;.*$/', '', $line));
        if ($line === '') {
            continue;
        }
        if (preg_match('/^\$ORIGIN\s+(\S+)/i', $line, $m)) {
            $origin = strtolower(rtrim($m[1], '.'));
            continue;
        }
        if (preg_match('/^\$TTL\s+(\d+)/i', $line, $m)) {
            $defaultTtl = (int) $m[1];
            continue;
        }
        if (preg_match('/^\$/', $line)) {
            continue;
        }

        $parts = preg_split('/\s+/', $line);
        if (count($parts) < 2) {
            continue;
        }
        $name = array_shift($parts);
        $ttl = $defaultTtl;
        if (isset($parts[0]) && ctype_digit($parts[0])) {
            $ttl = (int) array_shift($parts);
        }
        if (isset($parts[0]) && in_array(strtoupper($parts[0]), ['IN', 'CH', 'HS'], true)) {
            array_shift($parts);
        }
        $type = strtoupper((string) array_shift($parts));
        $rest = implode(' ', $parts);

        if (!in_array($type, whmcs_dns_manager_types(), true)) {
            $skipped++;
            continue;
        }

        // nome relativo
        $name = strtolower($name);
        if ($name === '@') {
            $name = '';
        } elseif (!str_ends_with($name, '.')) {
            $name = $name . '.' . $origin;
        }
        $name = whmcs_dns_manager_normalize_name($name, $domain);

        if ($type === 'TXT') {
            $value = trim($rest);
        } elseif ($type === 'MX') {
            if (!preg_match('/^(\d+)\s+(\S+)$/', trim($rest), $m)) {
                $skipped++;
                continue;
            }
            $value = rtrim($m[2], '.');
            $priority = (int) $m[1];
            $records[] = ['type' => 'MX', 'name' => $name, 'value' => $value, 'ttl' => $ttl, 'priority' => $priority];
            continue;
        } else {
            $value = rtrim(trim($rest), '.');
        }

        if ($value === '') {
            $skipped++;
            continue;
        }
        $records[] = ['type' => $type, 'name' => $name, 'value' => $value, 'ttl' => $ttl, 'priority' => null];
    }

    return ['records' => $records, 'skipped' => $skipped];
}


/**
 * View do novo DNS Manager (client area).
 */
function whmcs_dns_manager_view(array $vars, int $clientId): array
{
    $requested = strtolower(trim((string) ($_REQUEST['domain'] ?? '')));
    $domainRow = null;
    if ($requested !== '') {
        $domainRow = Capsule::table('tbldomains')
            ->select('id', 'domain', 'status')
            ->where('userid', $clientId)
            ->where('domain', $requested)
            ->first();
    }
    if (!$domainRow) {
        // primeiro dominio do cliente que tenha zona
        $zones = Capsule::table('zones')->where('client_id', $clientId)->orderBy('domain_name')->get();
        foreach ($zones as $z) {
            $d = Capsule::table('tbldomains')->select('id', 'domain', 'status')
                ->where('userid', $clientId)->where('domain', (string) $z->domain_name)->first();
            if ($d) {
                $domainRow = $d;
                break;
            }
        }
    }

    if (!$domainRow) {
        return [
            'pagetitle' => 'DNS Pro',
            'templatefile' => 'dnsmanager',
            'requirelogin' => true,
            'breadcrumb' => ['clientarea.php' => 'Área do Cliente', 'clientarea.php?action=domains' => 'Meus Domínios'],
            'vars' => ['error' => 'Nenhum domínio com DNS habilitado encontrado na sua conta.'],
        ];
    }

    $domain = (string) $domainRow->domain;
    if (!function_exists('whmcs_dnspro_service_state')) {
        $serviceLib = __DIR__ . '/service.php';
        if (file_exists($serviceLib)) {
            require_once $serviceLib;
        }
    }
    if (function_exists('whmcs_dnspro_service_state')) {
        $svcState = whmcs_dnspro_service_state($domain, $clientId);
        if (!$svcState['allowed']) {
            return [
                'pagetitle' => 'DNS Pro - ' . $domain,
                'templatefile' => 'dnsmanager',
                'requirelogin' => true,
                'breadcrumb' => [
                    'clientarea.php' => 'Área do Cliente',
                    'clientarea.php?action=domains' => 'Meus Domínios',
                    'clientarea.php?action=domaindetails&id=' . (int) $domainRow->id => $domain,
                    'index.php?m=whmcs_dns&domain=' . urlencode($domain) => 'DNS Pro',
                ],
                'vars' => ['error' => whmcs_dns_manager_suspended_message((string) $svcState['status'])],
            ];
        }
    }
    $zone = whmcs_dns_manager_zone($domain, $clientId);
    $ns = whmcs_dns_get_domain_ns((int) $domainRow->id);

    return [
        'pagetitle' => 'DNS Pro - ' . $domain,
        'templatefile' => 'dnsmanager',
        'requirelogin' => true,
        'breadcrumb' => [
            'clientarea.php' => 'Área do Cliente',
            'clientarea.php?action=domains' => 'Meus Domínios',
            'clientarea.php?action=domaindetails&id=' . (int) $domainRow->id => $domain,
            'index.php?m=whmcs_dns&domain=' . urlencode($domain) => 'DNS Pro',
        ],
        'vars' => [
            'domain' => $domain,
            'domainId' => (int) $domainRow->id,
            'domainStatus' => (string) $domainRow->status,
            'zone' => $zone,
            'records' => $zone ? whmcs_dns_manager_rows((int) $zone->id) : [],
            'recordsJson' => json_encode($zone ? whmcs_dns_manager_rows((int) $zone->id) : [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'typesJson' => json_encode(whmcs_dns_manager_types()),
            'nsText' => $ns['ok'] ? implode(', ', $ns['ns']) : '',
            'nsOk' => $ns['ok'],
            'types' => whmcs_dns_manager_types(),
            'csrfToken' => whmcs_dns_manager_token(),
            'apiUrl' => 'index.php?m=whmcs_dns&view=api',
            'exportUrl' => 'index.php?m=whmcs_dns&view=export&domain=' . urlencode($domain),
            'legacyUrl' => 'index.php?m=whmcs_dns&view=legacy&domain=' . urlencode($domain),
            'nameserversUrl' => 'index.php?m=whmcs_dns&view=nameservers&domain=' . urlencode($domain),
        ],
    ];
}
