{if $error}
    <div class="alert alert-warning mb-3">{$error|escape}</div>
{else}
<div class="d-flex flex-wrap align-items-center mb-3" style="gap:.75rem;">
    <div class="flex-grow-1">
        <h2 class="mb-0">DNS Pro</h2>
        <div class="small text-muted">
            {$domain|escape}
            {if $nsText} · Nameservers: {$nsText|escape}{/if}
            {if !$nsOk} · <span class="text-warning">não foi possível ler os nameservers agora</span>{/if}
        </div>
    </div>
    <div class="d-flex" style="gap:.5rem;">
        <a class="btn btn-outline-secondary" href="{$exportUrl|escape}">Exportar</a>
        <button type="button" class="btn btn-outline-secondary" id="dnsImportBtn">Importar</button>
        <button type="button" class="btn btn-primary" id="dnsAddBtn" {if !$zone}disabled{/if}>Adicionar registro</button>
    </div>
</div>

{if !$zone}
    <div class="alert alert-info">DNS não está habilitado para este domínio. Habilite na tela do domínio (DNS – Nomes Servidores) para gerenciar os registros.</div>
{else}
<div id="dnsAlert" class="alert d-none" role="alert"></div>

<div class="table-responsive">
    <table class="table table-striped table-bordered align-middle" id="dnsTable">
        <thead>
            <tr>
                <th style="width:26%;">Nome</th>
                <th style="width:10%;">Tipo</th>
                <th>Valor</th>
                <th style="width:10%;">TTL</th>
                <th style="width:12%;">Ações</th>
            </tr>
        </thead>
        <tbody id="dnsTableBody"></tbody>
    </table>
</div>

<div class="modal fade" id="dnsRecordModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="dnsRecordTitle">Adicionar registro</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Fechar"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <input type="hidden" id="dnsRecordId" value="" />
        <div class="form-row">
            <div class="form-group col-md-3">
                <label for="dnsType">Tipo</label>
                <select class="form-control" id="dnsType"></select>
                <small class="form-text text-muted d-none" id="dnsTypeLocked">O tipo não pode ser alterado. Para mudar o tipo, exclua e crie um novo registro.</small>
            </div>
            <div class="form-group col-md-9">
                <label for="dnsName" id="dnsNameLabel">Nome</label>
                <input type="text" class="form-control" id="dnsName" placeholder="@ para a raiz" autocomplete="off" />
                <small class="form-text text-muted" id="dnsNameHelp"></small>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group col-md-8">
                <label for="dnsValue" id="dnsValueLabel">Valor</label>
                <input type="text" class="form-control" id="dnsValue" autocomplete="off" />
                <small class="form-text text-muted" id="dnsValueHelp"></small>
            </div>
            <div class="form-group col-md-4" id="dnsPriorityWrap" style="display:none;">
                <label for="dnsPriority" id="dnsPriorityLabel">Prioridade</label>
                <input type="number" class="form-control" id="dnsPriority" min="0" max="65535" value="10" />
            </div>
        </div>
        <div class="form-row" id="dnsSrvExtra" style="display:none;">
            <div class="form-group col-md-6">
                <label for="dnsWeight">Peso (weight)</label>
                <input type="number" class="form-control" id="dnsWeight" min="0" max="65535" value="0" />
            </div>
            <div class="form-group col-md-6">
                <label for="dnsPort">Porta (port)</label>
                <input type="number" class="form-control" id="dnsPort" min="1" max="65535" value="5060" />
            </div>
        </div>
        <div class="form-row" id="dnsCaaExtra" style="display:none;">
            <div class="form-group col-md-6">
                <label for="dnsFlags">Flags</label>
                <select class="form-control" id="dnsFlags">
                    <option value="0">0 (padrão)</option>
                    <option value="128">128 (crítico)</option>
                </select>
            </div>
            <div class="form-group col-md-6">
                <label for="dnsTag">Tag</label>
                <select class="form-control" id="dnsTag">
                    <option value="issue">issue</option>
                    <option value="issuewild">issuewild</option>
                    <option value="iodef">iodef</option>
                </select>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group col-md-4">
                <label for="dnsTtl">TTL (segundos)</label>
                <input type="number" class="form-control" id="dnsTtl" min="60" max="86400" value="3600" />
            </div>
        </div>
        <div class="alert alert-danger d-none" id="dnsModalError" role="alert"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
        <button type="button" class="btn btn-primary" id="dnsSaveBtn">Salvar</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="dnsImportModal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Importar registros de DNS</h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Fechar"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="alert alert-warning">
            A importação é um <strong>facilitador</strong> e <strong>não garante</strong> a importação completa dos dados.
            Revise os registros após importar e ajuste o que faltar.
        </div>
        <ul class="nav nav-tabs" role="tablist">
            <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#dnsImpAuto" role="tab">Automático</a></li>
            <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#dnsImpFile" role="tab">Por arquivo</a></li>
        </ul>
        <div class="tab-content pt-3">
            <div class="tab-pane fade show active" id="dnsImpAuto" role="tabpanel">
                <p class="small text-muted">Detecta os registros publicados no DNS atual do domínio. A descoberta é limitada: nomes comuns e registros na raiz.</p>
                <button type="button" class="btn btn-outline-primary btn-sm" id="dnsDiscoverBtn">Buscar registros</button>
            </div>
            <div class="tab-pane fade" id="dnsImpFile" role="tabpanel">
                <p class="small text-muted">Envie um arquivo de zona BIND (.zone/.txt). É o caminho completo para importar todos os registros.</p>
                <input type="file" class="form-control-file" id="dnsZoneFile" accept=".zone,.txt,text/plain" />
                <button type="button" class="btn btn-outline-primary btn-sm mt-2" id="dnsParseBtn">Ler arquivo</button>
            </div>
        </div>

        <div id="dnsImportError" class="alert alert-danger d-none mt-3" role="alert"></div>
        <div id="dnsImportList" class="mt-3 d-none">
            <div class="d-flex align-items-center mb-2" style="gap:1rem;">
                <label class="mb-0"><input type="checkbox" id="dnsSelectAll" /> Selecionar todas</label>
                <span class="small text-muted" id="dnsImportCount"></span>
            </div>
            <div class="table-responsive" style="max-height:320px;overflow:auto;">
                <table class="table table-sm table-bordered mb-0">
                    <thead><tr><th style="width:40px;"></th><th>Nome</th><th>Tipo</th><th>Valor</th></tr></thead>
                    <tbody id="dnsImportBody"></tbody>
                </table>
            </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
        <button type="button" class="btn btn-primary" id="dnsImportApply" disabled>Importar selecionadas</button>
      </div>
    </div>
  </div>
</div>
{/if}

<script>
    window.LKN_DNS = {
        api: {$apiUrl|json_encode nofilter},
        exportUrl: {$exportUrl|json_encode nofilter},
        domain: {$domain|json_encode nofilter},
        token: {$csrfToken|json_encode nofilter},
        types: {$typesJson nofilter},
        records: {$recordsJson nofilter}
    };
</script>
{literal}
<script>
(function () {
    var CFG = window.LKN_DNS || {api:'',domain:'',token:'',types:[],records:[]};

    var records = Array.isArray(CFG.records) ? CFG.records : [];
    var importRows = [];

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
        });
    }

    function alertBox(msg, type) {
        var box = document.getElementById('dnsAlert');
        if (!box) { return; }
        box.className = 'alert alert-' + (type || 'success');
        box.textContent = msg;
        box.classList.remove('d-none');
        window.setTimeout(function () { box.classList.add('d-none'); }, 6000);
    }

    function api(action, data) {
        var body = new URLSearchParams();
        body.append('token', CFG.token);
        body.append('domain', CFG.domain);
        body.append('action', action);
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (v === null || v === undefined) { return; }
            body.append(k, typeof v === 'object' ? JSON.stringify(v) : v);
        });
        return fetch(CFG.api, {method: 'POST', credentials: 'same-origin', body: body, headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { return r.json(); })
            .catch(function () { return {ok: false, error: 'Falha de comunicacao. Tente novamente.'}; });
    }

    var TYPES = {
        A:     {v: ['Endereço IPv4', 'Ex.: 200.201.218.147'], n: ['Nome', '@ para a raiz ou um subdomínio']},
        AAAA:  {v: ['Endereço IPv6', 'Ex.: 2606:4700::6810:84e5'], n: ['Nome', '@ para a raiz ou um subdomínio']},
        CNAME: {v: ['Destino', 'Ex.: www.exemplo.com'], n: ['Nome', '@ para a raiz ou um subdomínio']},
        TXT:   {v: ['Conteúdo', 'Texto livre (SPF, verificações...)'], n: ['Nome', '@ para a raiz ou um subdomínio']},
        MX:    {v: ['Servidor de e-mail', 'Ex.: mail.exemplo.com'], n: ['Nome', '@ para a raiz ou um subdomínio'], prio: 'Prioridade (menor = preferido)'},
        SRV:   {v: ['Destino', 'Hostname do serviço (ex.: sipserver.exemplo.com)'], n: ['Serviço', 'Formato _servico._protocolo, ex.: _sip._tcp'], prio: 'Prioridade', srv: true},
        CAA:   {v: ['Autoridade certificadora', 'Ex.: letsencrypt.org (ou mailto:/URL quando iodef)'], n: ['Nome', '@ para a raiz ou um subdomínio'], caa: true},
        NS:    {v: ['Servidor de nomes', 'Ex.: ns1.exemplo.com'], n: ['Nome', '@ para a raiz ou um subdomínio']},
        PTR:   {v: ['Hostname de destino', 'Ex.: host.exemplo.com'], n: ['Nome', 'Registro PTR']},
        RDR:   {v: ['URL de destino', 'Ex.: https://exemplo.com/pagina'], n: ['Nome', 'Subdomínio que será redirecionado']},
        TLSA:  {v: ['RDATA', 'Formato: uso seletor tipo hash (ex.: 3 1 1 abcdef...)'], n: ['Nome', 'Formato _porta._protocolo, ex.: _443._tcp']}
    };

    function displayValue(r) {
        if (r.type === 'MX') { return '<span class="badge badge-light">' + esc(r.priority) + '</span> ' + esc(r.value); }
        if (r.type === 'SRV') {
            return '<span class="badge badge-light">' + esc(r.priority) + ' ' + esc(r.weight) + ' ' + esc(r.port) + '</span> ' + esc(r.editValue || r.value);
        }
        if (r.type === 'CAA') {
            return '<span class="badge badge-light">' + esc(r.flags) + ' ' + esc(r.tag) + '</span> ' + esc(r.editValue || r.value);
        }
        return esc(r.value);
    }

    function render() {
        var tb = document.getElementById('dnsTableBody');
        if (!tb) { return; }
        if (!records.length) {
            tb.innerHTML = '<tr><td colspan="5" class="text-muted">Nenhum registro encontrado.</td></tr>';
            return;
        }
        tb.innerHTML = records.map(function (r) {
            return '<tr data-id="' + r.id + '">' +
                '<td>' + (r.host ? esc(r.host) : '@') + '</td>' +
                '<td><span class="badge badge-info">' + esc(r.type) + '</span></td>' +
                '<td style="word-break:break-all;">' + displayValue(r) + '</td>' +
                '<td>' + esc(r.ttl || 3600) + '</td>' +
                '<td><button type="button" class="btn btn-sm btn-outline-primary" data-edit="' + r.id + '">Editar</button> ' +
                '<button type="button" class="btn btn-sm btn-outline-danger" data-del="' + r.id + '">Excluir</button></td>' +
                '</tr>';
        }).join('');
    }

    function setTypeFields(type, locked) {
        var info = TYPES[type] || {v: ['Valor', ''], n: ['Nome', '']};
        var label = document.getElementById('dnsValueLabel');
        var help = document.getElementById('dnsValueHelp');
        var input = document.getElementById('dnsValue');
        var nameLabel = document.getElementById('dnsNameLabel');
        var nameHelp = document.getElementById('dnsNameHelp');
        var prio = document.getElementById('dnsPriorityWrap');
        var prioLabel = document.getElementById('dnsPriorityLabel');
        var srv = document.getElementById('dnsSrvExtra');
        var caa = document.getElementById('dnsCaaExtra');
        var sel = document.getElementById('dnsType');
        var note = document.getElementById('dnsTypeLocked');

        if (label) label.textContent = info.v[0];
        if (help) help.textContent = info.v[1];
        if (input) input.placeholder = info.v[1];
        if (nameLabel) nameLabel.textContent = info.n[0];
        if (nameHelp) nameHelp.textContent = info.n[1];
        if (prio) prio.style.display = (type === 'MX' || type === 'SRV') ? '' : 'none';
        if (prioLabel) prioLabel.textContent = info.prio || 'Prioridade';
        if (srv) srv.style.display = info.srv ? '' : 'none';
        if (caa) caa.style.display = info.caa ? '' : 'none';
        if (sel) sel.disabled = !!locked;
        if (note) note.classList.toggle('d-none', !locked);
    }

    function openRecordModal(rec) {
        var modal = window.jQuery ? window.jQuery('#dnsRecordModal') : null;
        var type = rec ? rec.type : 'A';
        document.getElementById('dnsRecordId').value = rec ? rec.id : '';
        document.getElementById('dnsType').value = type;
        document.getElementById('dnsName').value = rec ? rec.host : '';
        document.getElementById('dnsValue').value = rec ? String(rec.editValue || rec.value).replace(/^"|"$/g, '').replace(/&quot;/g, '"').replace(/&amp;/g, '&') : '';
        document.getElementById('dnsTtl').value = rec ? (rec.ttl || 3600) : 3600;
        document.getElementById('dnsPriority').value = rec && rec.priority != null ? rec.priority : 10;
        document.getElementById('dnsWeight').value = rec && rec.weight != null ? rec.weight : 0;
        document.getElementById('dnsPort').value = rec && rec.port != null ? rec.port : 5060;
        document.getElementById('dnsFlags').value = rec && rec.flags != null ? String(rec.flags) : '0';
        document.getElementById('dnsTag').value = rec && rec.tag ? rec.tag : 'issue';
        document.getElementById('dnsRecordTitle').textContent = rec ? 'Editar registro ' + type : 'Adicionar registro';
        document.getElementById('dnsModalError').classList.add('d-none');
        setTypeFields(type, !!rec);
        if (modal) { modal.modal('show'); }
    }

    function saveRecord() {
        var id = document.getElementById('dnsRecordId').value;
        var payload = {
            name: document.getElementById('dnsName').value,
            value: document.getElementById('dnsValue').value,
            ttl: document.getElementById('dnsTtl').value,
            priority: document.getElementById('dnsPriority').value,
            weight: document.getElementById('dnsWeight').value,
            port: document.getElementById('dnsPort').value,
            flags: document.getElementById('dnsFlags').value,
            tag: document.getElementById('dnsTag').value
        };
        var action = id ? 'record.update' : 'record.add';
        if (id) { payload.id = id; } else { payload.type = document.getElementById('dnsType').value; }
        var btn = document.getElementById('dnsSaveBtn');
        btn.disabled = true;
        btn.textContent = 'Salvando...';
        api(action, payload).then(function (res) {
            btn.disabled = false;
            btn.textContent = 'Salvar';
            if (!res.ok) {
                var err = document.getElementById('dnsModalError');
                err.textContent = res.error || 'Não foi possível salvar.';
                err.classList.remove('d-none');
                return;
            }
            records = res.records || [];
            render();
            if (window.jQuery) { window.jQuery('#dnsRecordModal').modal('hide'); }
            alertBox(id ? 'Registro atualizado.' : 'Registro adicionado.', 'success');
        });
    }

    function deleteRecord(id) {
        if (!window.confirm('Excluir este registro?')) { return; }
        api('record.delete', {id: id}).then(function (res) {
            if (!res.ok) { alertBox(res.error || 'Não foi possível excluir.', 'danger'); return; }
            records = res.records || [];
            render();
            alertBox('Registro excluído.', 'success');
        });
    }

    function renderImportList(rows) {
        importRows = rows || [];
        var body = document.getElementById('dnsImportBody');
        body.innerHTML = importRows.map(function (r, i) {
            var val = r.type === 'MX' ? ((r.priority != null ? r.priority : 10) + ' ' + r.value) : r.value;
            return '<tr><td><input type="checkbox" class="dns-import-check" data-i="' + i + '" checked /></td>' +
                '<td>' + (r.name ? esc(r.name) : '@') + '</td><td>' + esc(r.type) + '</td><td style="word-break:break-all;">' + esc(val) + '</td></tr>';
        }).join('');
        document.getElementById('dnsImportList').classList.remove('d-none');
        document.getElementById('dnsImportError').classList.add('d-none');
        document.getElementById('dnsImportCount').textContent = importRows.length + ' registro(s) encontrado(s)';
        document.getElementById('dnsSelectAll').checked = true;
        document.getElementById('dnsImportApply').disabled = importRows.length === 0;
    }

    function importError(msg) {
        var box = document.getElementById('dnsImportError');
        box.textContent = msg || 'Não foi possível importar.';
        box.classList.remove('d-none');
        document.getElementById('dnsImportList').classList.add('d-none');
        document.getElementById('dnsImportApply').disabled = true;
    }

    function applyImport() {
        var selected = [];
        Array.prototype.forEach.call(document.querySelectorAll('.dns-import-check'), function (cb) {
            if (cb.checked) { selected.push(importRows[parseInt(cb.getAttribute('data-i'), 10)]); }
        });
        if (!selected.length) { return; }
        var btn = document.getElementById('dnsImportApply');
        btn.disabled = true;
        btn.textContent = 'Importando...';
        api('import.apply', {items: selected}).then(function (res) {
            btn.disabled = false;
            btn.textContent = 'Importar selecionadas';
            if (!res.ok) { importError(res.error); return; }
            records = res.records || [];
            render();
            if (window.jQuery) { window.jQuery('#dnsImportModal').modal('hide'); }
            var failed = (res.results || []).filter(function (r) { return !r.ok; }).length;
            alertBox('Importados: ' + (res.created || 0) + (failed ? ' · falhas: ' + failed : '') +
                '. Confira os registros: a importação é um facilitador e não garante a importação completa.', failed ? 'warning' : 'success');
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var sel = document.getElementById('dnsType');
        if (sel) {
            sel.innerHTML = CFG.types.map(function (t) { return '<option value="' + t + '">' + t + '</option>'; }).join('');
            sel.addEventListener('change', function () { setTypeFields(sel.value); });
        }
        var addBtn = document.getElementById('dnsAddBtn');
        if (addBtn) { addBtn.addEventListener('click', function () { openRecordModal(null); }); }
        var saveBtn = document.getElementById('dnsSaveBtn');
        if (saveBtn) { saveBtn.addEventListener('click', saveRecord); }
        var tb = document.getElementById('dnsTableBody');
        if (tb) {
            tb.addEventListener('click', function (e) {
                var edit = e.target.getAttribute('data-edit');
                var del = e.target.getAttribute('data-del');
                if (edit) {
                    var rec = records.filter(function (r) { return String(r.id) === String(edit); })[0];
                    if (rec) { openRecordModal(rec); }
                }
                if (del) { deleteRecord(del); }
            });
        }
        var impBtn = document.getElementById('dnsImportBtn');
        if (impBtn) {
            impBtn.addEventListener('click', function () {
                importRows = [];
                document.getElementById('dnsImportList').classList.add('d-none');
                document.getElementById('dnsImportError').classList.add('d-none');
                document.getElementById('dnsZoneFile').value = '';
                if (window.jQuery) { window.jQuery('#dnsImportModal').modal('show'); }
            });
        }
        var discBtn = document.getElementById('dnsDiscoverBtn');
        if (discBtn) {
            discBtn.addEventListener('click', function () {
                discBtn.disabled = true;
                discBtn.textContent = 'Buscando...';
                api('import.discover', {}).then(function (res) {
                    discBtn.disabled = false;
                    discBtn.textContent = 'Buscar registros';
                    if (!res.ok) { importError(res.error || 'Não foi possível importar.'); return; }
                    renderImportList(res.records || []);
                });
            });
        }
        var parseBtn = document.getElementById('dnsParseBtn');
        if (parseBtn) {
            parseBtn.addEventListener('click', function () {
                var file = document.getElementById('dnsZoneFile').files[0];
                if (!file) { importError('Selecione um arquivo.'); return; }
                var reader = new FileReader();
                reader.onload = function () {
                    parseBtn.disabled = true;
                    api('import.parse', {content: String(reader.result || '')}).then(function (res) {
                        parseBtn.disabled = false;
                        if (!res.ok) { importError(res.error || 'Não foi possível importar.'); return; }
                        renderImportList(res.records || []);
                    });
                };
                reader.readAsText(file);
            });
        }
        var selectAll = document.getElementById('dnsSelectAll');
        if (selectAll) {
            selectAll.addEventListener('change', function () {
                Array.prototype.forEach.call(document.querySelectorAll('.dns-import-check'), function (cb) { cb.checked = selectAll.checked; });
            });
        }
        var applyBtn = document.getElementById('dnsImportApply');
        if (applyBtn) { applyBtn.addEventListener('click', applyImport); }

        render();
    });
})();
</script>
{/literal}
{/if}
