<?php
/**
 * DNS Pro - modulo de servidor WHMCS (Link Nacional)
 *
 * Provisiona a zona no provedor via Cardo (addon whmcs_dns) e aponta o
 * dominio para os nameservers do DNS Pro quando o registrar permite.
 * Sem servidor dedicado (RequiresServer = false).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function dnspro_MetaData()
{
    return [
        'DisplayName' => 'DNS Pro (Link Nacional)',
        'APIVersion' => '1.1',
        'RequiresServer' => false,
    ];
}

function dnspro_ConfigOptions()
{
    return [
        'max_records' => [
            'FriendlyName' => 'Máximo de registros por zona',
            'Type' => 'text',
            'Size' => '8',
            'Default' => '100',
            'Description' => '0 = ilimitado',
        ],
        'parking_ip' => [
            'FriendlyName' => 'IP de parking (suspensão)',
            'Type' => 'text',
            'Size' => '20',
            'Default' => '',
            'Description' => 'Reservado para a suspensão com página de serviço pausado. Vazio = apenas bloqueia edição.',
        ],
    ];
}

function dnspro_load_lib()
{
    $lib = __DIR__ . '/../../addons/whmcs_dns/lib/service.php';
    if (!file_exists($lib)) {
        return false;
    }
    require_once $lib;
    return true;
}

function dnspro_CreateAccount(array $params)
{
    if (!dnspro_load_lib()) {
        return 'Biblioteca do addon whmcs_dns não encontrada. Ative o addon DNS.';
    }

    $domain = (string) ($params['domain'] ?? '');
    $clientId = (int) ($params['clientsdetails']['userid'] ?? 0);
    $serviceId = (int) ($params['serviceid'] ?? 0);

    if ($domain === '' || $clientId <= 0) {
        return 'Domínio ou cliente ausente no pedido.';
    }

    // Cliente que volta dentro da retencao: restaura o snapshot em vez de criar vazio.
    $restore = whmcs_dnspro_restore_zone($domain, $clientId);
    if (!empty($restore['restored'])) {
        whmcs_dnspro_set_state($domain, $clientId, 'active');
        $domainId = (int) \WHMCS\Database\Capsule::table('tbldomains')->where('userid', $clientId)->where('domain', $domain)->value('id');
        if ($domainId > 0) {
            \WHMCS\Database\Capsule::table('mod_whmcs_dns_domain_state')->where('domain_id', $domainId)->update(['mode' => 'dnspro', 'service_id' => $serviceId]);
        }
        logActivity("WHMCS-DNS Pro: conta criada com restauracao de backup dominio={$domain} cliente={$clientId} registros={$restore['restored']}");
        return 'success';
    }

    $res = whmcs_dnspro_create_zone($domain, $clientId, $serviceId);
    if (!$res['ok']) {
        return 'Falha ao criar a zona: ' . (string) $res['error'];
    }

    return 'success';
}

function dnspro_SuspendAccount(array $params)
{
    if (!dnspro_load_lib()) {
        return 'Biblioteca do addon whmcs_dns não encontrada.';
    }

    $domain = (string) ($params['domain'] ?? '');
    $clientId = (int) ($params['clientsdetails']['userid'] ?? 0);
    $serviceId = (int) ($params['serviceid'] ?? 0);

    // Snapshot antes de derrubar; se nao der para ler a zona, nao apaga.
    $snap = whmcs_dnspro_snapshot_zone($domain, $clientId, $serviceId, 'suspended');
    if (!$snap['ok']) {
        return 'Suspensao abortada: ' . (string) $snap['error'];
    }

    $res = whmcs_dnspro_delete_zone_strict($domain, $clientId);
    if (!$res['ok']) {
        return 'Suspensao parcial: snapshot gerado mas a zona nao foi apagada. ' . (string) $res['error'];
    }

    whmcs_dnspro_set_state($domain, $clientId, 'suspended');
    logActivity("WHMCS-DNS Pro: servico suspenso e zona removida dominio={$domain} cliente={$clientId} registros_snapshot={$snap['records']}");
    return 'success';
}

function dnspro_UnsuspendAccount(array $params)
{
    if (!dnspro_load_lib()) {
        return 'Biblioteca do addon whmcs_dns não encontrada.';
    }

    $domain = (string) ($params['domain'] ?? '');
    $clientId = (int) ($params['clientsdetails']['userid'] ?? 0);

    $res = whmcs_dnspro_restore_zone($domain, $clientId);
    if (empty($res['restored']) && !empty($res['error'])) {
        // Snapshot ja usado (reativacao repetida) ou inexistente:
        // se a zona ja existe, nada a fazer; senao tenta criar uma vazia.
        $zoneExists = \WHMCS\Database\Capsule::table('zones')->where('domain_name', $domain)->first();
        if (!$zoneExists) {
            $created = whmcs_dnspro_create_zone($domain, $clientId, (int) ($params['serviceid'] ?? 0));
            if (!$created['ok']) {
                return 'Reativacao falhou: ' . (string) ($res['error'] ?: $created['error']);
            }
        }
    }

    whmcs_dnspro_set_state($domain, $clientId, 'active');
    logActivity("WHMCS-DNS Pro: servico reativado dominio={$domain} cliente={$clientId} registros_restaurados=" . (int) ($res['restored'] ?? 0));
    return 'success';
}

function dnspro_TerminateAccount(array $params)
{
    if (!dnspro_load_lib()) {
        return 'Biblioteca do addon whmcs_dns não encontrada.';
    }

    $domain = (string) ($params['domain'] ?? '');
    $clientId = (int) ($params['clientsdetails']['userid'] ?? 0);
    $snap = whmcs_dnspro_snapshot_zone($domain, $clientId, (int) ($params['serviceid'] ?? 0), 'terminated');
    if (!$snap['ok']) {
        return 'Encerramento abortado: ' . (string) $snap['error'];
    }

    $res = whmcs_dnspro_delete_zone_strict($domain, $clientId);
    if (!$res['ok']) {
        return 'Encerramento parcial: snapshot gerado mas a zona nao foi apagada. ' . (string) $res['error'];
    }

    whmcs_dnspro_set_state($domain, $clientId, 'terminated');
    logActivity("WHMCS-DNS Pro: servico encerrado dominio={$domain} cliente={$clientId} backup_id={$snap['id']} registros={$snap['records']}");

    return 'success';
}

function dnspro_AdminServicesTabFields(array $params)
{
    if (!dnspro_load_lib()) {
        return [];
    }

    $domain = (string) ($params['domain'] ?? '');
    $zone = \WHMCS\Database\Capsule::table('zones')->where('domain_name', $domain)->first();

    $backups = [];
    try {
        whmcs_dnspro_ensure_backup_table();
        foreach (Capsule::table('mod_whmcs_dns_zone_backup')->where('domain', $domain)->orderBy('id', 'desc')->limit(3)->get() as $b) {
            $backups[] = '#' . (int) $b->id . ' ' . (string) $b->reason . ' ' . (string) $b->created_at
                . ' (' . (int) $b->records_count . ' reg)' . ($b->restored_at ? ' restaurado ' . $b->restored_at : '')
                . ($b->purge_after ? ' expurgo ' . $b->purge_after : '');
        }
    } catch (\Throwable $e) {
        $backups[] = 'erro ao ler backups';
    }

    return [
        'Zona DNS' => $zone ? ('#' . (int) $zone->id . ' (provider: ' . (string) json_decode((string) $zone->config, true)['provider'] . ')') : 'não criada',
        'Backups' => $backups ? implode(' | ', $backups) : 'nenhum',
    ];
}
