(() => {
    'use strict';
    const config = JSON.parse(document.getElementById('sm-config').textContent);
    const content = document.getElementById('sm-content');
    const status = document.getElementById('sm-status');
    const dialog = document.getElementById('sm-dialog');
    const dialogBody = document.getElementById('sm-dialog-body');
    const dialogActions = document.getElementById('sm-dialog-actions');
    const scopeLabel = 'Distro PostgreSQL server';
    const query = new URLSearchParams(location.search);
    const embed = query.get('embed') === '1';
    let view = query.get('view') || '';
    const views = {overview:'Overview',backups:'Backups',advanced:'Advanced'};
    if (!views[view]) view = 'overview';
    let search = (query.get('q') || '').slice(0,120);
    let offset = Math.max(0, Math.min(1000000, Number(query.get('offset')) || 0));
    let busy = false, dirty = false, generation = 0;
    // Full-cluster rows have no Restore button, so point users at the row rather than one action.
    const largeBackupHint = 'place the file in a server backup folder and find it in the backup list; its row shows the supported restore method. Full-server (cluster) backups use Recover safely there.';
    let recoveryTimer = null;

    // DOM-only rendering keeps SQL filenames, database names and server messages inert.
    function el(tag, text, cls) {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) node.textContent = String(text);
        if (cls) node.className = cls;
        return node;
    }
    function button(text, handler, cls = '') {
        const node = el('button', text, cls);
        node.type = 'button';
        node.addEventListener('click', handler);
        return node;
    }
    function link(text, targetView, cls = 'sm-button') {
        const node = el('a', text, cls);
        node.href = '?view=' + targetView + (embed ? '&embed=1' : '');
        return node;
    }
    function note(text, cls = 'sm-help') { return el('p', text, cls); }
    function bytes(value) {
        if (value === null || value === undefined) return 'Not recorded';
        const n = Math.max(0, Number(value) || 0);
        const unit = n ? Math.min(4, Math.floor(Math.log(n) / Math.log(1024))) : 0;
        return (n / 1024 ** unit).toLocaleString(undefined, {maximumFractionDigits:1}) + ' ' + ['B','KB','MB','GB','TB'][unit];
    }
    function number(value) { return value === null || value === undefined ? 'Not recorded' : Number(value).toLocaleString(); }
    function date(value) {
        if (!value) return 'Not recorded';
        const parsed = new Date(value);
        return Number.isNaN(parsed.getTime()) ? String(value) : parsed.toLocaleString(undefined, {dateStyle:'medium',timeStyle:'short'});
    }
    function duration(seconds) {
        if (seconds === null || seconds === undefined) return '—';
        const s = Math.max(0, Math.floor(Number(seconds) || 0));
        if (s < 60) return s + ' s';
        if (s < 3600) return Math.floor(s / 60) + ' min';
        if (s < 86400) return Math.floor(s / 3600) + ' h ' + Math.floor(s % 3600 / 60) + ' min';
        return Math.floor(s / 86400) + ' d ' + Math.floor(s % 86400 / 3600) + ' h';
    }
    function announce(text, kind = '') { status.textContent = text; status.className = 'sm-status ' + kind; }
    function toolbar(title, description, searchable = false) {
        const row = el('div', null, 'sm-toolbar');
        const heading = el('div', null, 'sm-toolbar-heading'); heading.append(el('h2', title), note(description)); row.append(heading);
        if (searchable) {
            const form = el('form'); const input = el('input');
            input.type = 'search'; input.value = search; input.maxLength = 120;
            input.placeholder = 'Search ' + title.toLowerCase(); input.setAttribute('aria-label', input.placeholder);
            const submit = el('button','Search'); submit.type = 'submit'; form.append(input, submit);
            form.addEventListener('submit', event => { event.preventDefault(); search = input.value.trim(); offset = 0; load(); });
            row.append(form);
        }
        return row;
    }
    function panel(title) {
        const node = el('section', null, 'sm-panel');
        if (title) node.append(el('h3',title,null));
        return node;
    }
    function metrics(items) {
        const list = el('dl', null, 'sm-metrics');
        items.forEach(([label,value,small]) => { const item = el('div', null, 'sm-metric'); item.append(el('dt',label),el('dd',value,small ? 'sm-small' : '')); list.append(item); });
        return list;
    }
    function table(headers, rows) {
        const wrap = el('div', null, 'sm-table-wrap'), grid = el('table', null, 'sm-table');
        wrap.tabIndex = 0;
        wrap.setAttribute('role', 'region');
        wrap.setAttribute('aria-label', headers[0] + ' results');
        const head = el('thead'), hr = el('tr'), body = el('tbody');
        headers.forEach(text => { const th = el('th',text); th.scope = 'col'; hr.append(th); });
        head.append(hr);
        rows.forEach(cells => {
            const row = el('tr');
            cells.forEach((value, i) => { const td = el('td'); td.dataset.label = headers[i]; td.append(value instanceof Node ? value : document.createTextNode(String(value))); row.append(td); });
            body.append(row);
        });
        grid.append(head,body); wrap.append(grid); return wrap;
    }
    function pager(list) {
        const node = el('div', null, 'sm-pager');
        node.append(note(list.total ? (list.offset + 1) + '–' + Math.min(list.offset + list.limit,list.total) + ' of ' + number(list.total) : '0 results'));
        const actions = el('div',null,'sm-actions');
        const prev = button('Previous', () => { offset = Math.max(0,offset - list.limit); load(); });
        const next = button('Next', () => { offset += list.limit; load(); });
        prev.disabled = offset === 0; next.disabled = offset + list.limit >= list.total;
        actions.append(prev,next); node.append(actions); return node;
    }
    function openDialog(title, body, actions = [], wide = false) {
        dialog.classList.toggle('sm-dialog-wide', wide);
        document.getElementById('sm-dialog-title').textContent = title;
        dialogBody.replaceChildren(...body);
        dialogActions.replaceChildren(button('Cancel', () => dialog.close()), ...actions);
        if (!dialog.open) dialog.showModal();
    }
    document.getElementById('sm-dialog-close').addEventListener('click', () => { if (!busy) dialog.close(); });
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    window.addEventListener('beforeunload', event => { if (busy || dirty) { event.preventDefault(); event.returnValue = ''; } });
    document.addEventListener('click', event => {
        const anchor = event.target.closest('a');
        if (busy && anchor) { event.preventDefault(); announce('Wait for the current operation to finish.'); }
    });
    function confirmAction(title, description, run, danger = true, extra = []) {
        openDialog(title, [note(description, 'sm-muted'), ...extra],
            [button(title, () => perform(run), danger ? 'sm-danger' : 'sm-primary')]);
    }
    async function request(url, options = {}) {
        const response = await fetch(url, {credentials:'same-origin', ...options});
        if (response.headers.get('Content-Disposition')?.includes('attachment')) {
            await response.body?.cancel();
            throw new Error('Use the Download button to save this backup through your browser.');
        }
        let data;
        try { data = await response.json(); } catch { throw new Error('The server response could not be read (HTTP ' + response.status + '). Check the Distro logs before repeating an operation.'); }
        if (!response.ok || data.ok !== true) {
            const error = new Error(data.error || data.message || 'The request failed.');
            error.details = data.details; throw error;
        }
        return data;
    }
    function action(operation, fields = {}) {
        if (['download_backup','export_backup','backup_database'].includes(operation)) {
            // A native POST streams the attachment through the browser download
            // manager while keeping the same CSRF token and confirmed scope.
            const form = el('form'); form.method = 'POST'; form.action = 'api/storage_action.php'; form.target = '_blank';
            form.hidden = true;
            const values = {mod:'all',operation,_sm_csrf:config.csrf,_sm_scope:scopeLabel,...fields,native_download:'1'};
            Object.entries(values).forEach(([key,value]) => {
                const input = el('input'); input.type = 'hidden'; input.name = key; input.value = value; form.append(input);
            });
            document.body.append(form); form.submit(); form.remove();
            return Promise.resolve({ok:true,download_requested:true,message:'Download requested. Your browser will show progress. If it cannot start, the download tab will explain why.'});
        }
        const body = new FormData();
        body.set('mod','all'); body.set('operation',operation); body.set('_sm_csrf',config.csrf); body.set('_sm_scope',scopeLabel);
        Object.entries(fields).forEach(([key,value]) => body.set(key,value));
        return request('api/storage_action.php', {method:'POST',body});
    }
    // Mutations are never retried automatically. Keep failures visible and scoped.
    async function perform(run, refresh = true) {
        if (busy) return;
        busy = true;
        const buttons = [...document.querySelectorAll('button,input,select,textarea')];
        const prior = buttons.map(node => node.disabled); buttons.forEach(node => node.disabled = true);
        announce('Working… Keep this page open. Large databases can take several minutes.');
        try {
            const data = await run();
            dialog.close(); if (!data?.preview) dirty = false;
            announce(data.message || 'Done.', 'sm-success');
            if (data.details?.length) showResult(data);
            if (refresh && !data.download_requested) await load();
            return data;
        } catch (error) {
            dialog.close(); announce(error.message, 'sm-error');
            if (error.details?.length) showResult({message:error.message,details:error.details});
        } finally {
            busy = false;
            buttons.forEach((node,i) => { if (node.isConnected) node.disabled = prior[i]; });
        }
    }
    function showResult(data) {
        const details = el('pre',null,'sm-result');
        details.textContent = data.details.map(item => (item.label || item.database || item.name || '') + ': ' + (item.warning ? 'Skipped (busy)' : item.ok ? 'Completed' : 'Failed') + '\n' + (item.output || '')).join('\n\n');
        openDialog('Operation results',[note(data.message),details]);
        dialogActions.replaceChildren(button('Close',()=>dialog.close()));
    }
    function field(label, name, type = 'text', value = '', help = '') {
        const wrap = el('div',null,'sm-field'), input = el(type === 'textarea' ? 'textarea' : 'input');
        input.id = 'sm-field-' + name; input.name = name;
        if (type !== 'textarea') input.type = type;
        const labelNode = el('label',label); labelNode.htmlFor = input.id;
        if (type === 'checkbox') { input.checked = value === true; labelNode.className = 'sm-check'; labelNode.prepend(input); wrap.append(labelNode); }
        else { input.value = value; wrap.append(labelNode,input); }
        if (help) { const hint = note(help); hint.id = input.id + '-help'; input.setAttribute('aria-describedby',hint.id); wrap.append(hint); }
        return {wrap,input};
    }

    function closeGamesBanner() { return note('Close your games and mod servers before changing databases.','sm-warning'); }
    // Mod databases whose server Control Panel has its own cleanup tools.
    const modDatabases = {chim:'CHIM (4)',dwemer:'CHIM (Legacy)',stobe:'STOBE',dialectic:'DIALECTIC',lorkhan:'LORKHAN'};
    function disk(space) { return space ? bytes(space.free) + ' free of ' + bytes(space.total) : 'Not readable'; }
    function healthMetrics(health) {
        const last = health.last_automatic;
        return [['PostgreSQL',health.version,true],['Running for',duration(Date.now() / 1000 - health.started),true],
            ['Connections',number(health.connections) + ' of ' + number(health.max_connections),true],
            [health.data_disk_label,disk(health.data_disk),true],
            ['Backup folder',bytes(health.backup_folder_bytes) + ' used · ' + disk(health.backup_disk),true],
            ['Last automatic backup',last ? date(last.modified * 1000) + ' · ' + bytes(last.size) : 'None yet',true],
            ['Automatic backups',health.automatic_enabled ? 'On' : 'Off',true]];
    }
    // Largest tables of one database, read-only, in a wide dialog.
    async function databaseDetails(name) {
        const host = el('div'); host.append(note('Loading tables…','sm-muted'));
        openDialog(name + ' details',[host],[],true);
        try {
            const data = await request('api/storage_tools.php?' + new URLSearchParams({view:'tables',db:name}));
            if (!host.isConnected) return;
            const parts = [note('The 20 largest tables. Dead rows are space that vacuum or Compact can reclaim.','sm-muted')];
            if (modDatabases[name]) parts.push(note('The ' + modDatabases[name] + ' server’s Control Panel has its own cleanup tools for this database.','sm-help'));
            if (data.tables.length) {
                const list = table(['Table','Total size','Data','Indexes','Rows (est.)','Dead rows','Last vacuum'],data.tables.map(item => [item.name,bytes(item.total_bytes),
                    bytes(item.table_bytes),bytes(item.index_bytes),number(item.rows),number(item.dead_rows) + ' (' + item.dead_percent + '%)',
                    item.last_vacuum ? date(item.last_vacuum * 1000) : 'Never']));
                list.classList.add('sm-table-data');
                parts.push(list);
            } else parts.push(note('No tables found.','sm-empty'));
            host.replaceChildren(...parts);
        } catch (error) {
            if (host.isConnected) host.replaceChildren(note(error.message,'sm-error'));
        }
    }
    function databaseActions(item) {
        const actions = el('div',null,'sm-actions');
        if (item.bytes === null) return actions;
        actions.append(button('Details',() => databaseDetails(item.name)),
            button('Back up',() => perform(() => action('backup_database',{database:item.name}),false)));
        // Compact all skips PostgreSQL's own maintenance database; so does the row action.
        if (item.name !== 'postgres') actions.append(button('Compact',() => confirmAction('Compact ' + item.name,
            'Reclaim unused space in ' + item.name + '. This locks its tables and can take a long time. If a table is in use, the database is skipped after 30 seconds. Close your games and stop the mod servers first.',
            () => action('compact_database',{database:item.name})),'sm-danger'));
        if (item.name !== 'postgres') actions.append(button('Duplicate',() => duplicateDatabase(item.name)));
        // The server enforces the protected list; the button is hidden only to avoid a dead end.
        if (!item.protected) actions.append(button('Delete',() => deleteDatabase(item),'sm-danger'));
        else {
            const locked = el('span','Protected','sm-muted');
            locked.title = 'Distro, mod and system databases cannot be deleted here.';
            actions.append(locked);
        }
        return actions;
    }
    function duplicateDatabase(name) {
        const copy = field('New database name','new_name','text','','Leave blank for copy_' + name + '_<date>_<time>. Lowercase letters, digits and underscores only; not a Distro or mod name, and not starting with custom_.');
        copy.input.maxLength = 63; copy.input.pattern = '[a-z_][a-z0-9_]{0,62}'; copy.input.autocomplete = 'off';
        openDialog('Duplicate ' + name,[note('Create a new database as an exact copy of ' + name + '. The copy needs ' + name + ' to have no open sessions and the database size plus 1 GB of free disk.','sm-muted'),
            note('While it copies, nothing can connect to ' + name + '. Close the games first.','sm-warning'),copy.wrap],[button('Duplicate',() => { if (copy.input.reportValidity()) perform(() => action('duplicate_database',{database:name,new_name:copy.input.value.trim()})); },'sm-primary')]);
    }
    function deleteDatabase(item) {
        const confirmName = field('Type ' + item.name + ' to confirm','confirm_name','text','');
        confirmName.input.autocomplete = 'off'; confirmName.input.spellcheck = false;
        const remove = button('Delete database',() => perform(() => action('delete_database',{database:item.name,confirm_name:confirmName.input.value})),'sm-danger');
        const why = note('Delete database stays disabled until the name above matches exactly.','sm-help');
        why.id = 'sm-delete-database-why'; remove.setAttribute('aria-describedby',why.id);
        remove.disabled = true;
        confirmName.input.addEventListener('input',() => { remove.disabled = confirmName.input.value !== item.name; });
        openDialog('Delete ' + item.name,[note('Permanently delete ' + item.name + ' (' + bytes(item.bytes) + '). A pg_dump backup is saved to the backup list first; if it fails or cannot be verified, nothing is deleted.','sm-muted'),
            note('Deletion is refused while any server or game is connected to this database. Restore the backup with pg_restore if you need it again.','sm-warning'),confirmName.wrap,why],[remove]);
    }
    // Every database in the cluster with its size, plus read-only server health.
    async function overview(ticket) {
        content.replaceChildren(toolbar('Databases','Every database on the Distro PostgreSQL server. Each mod server’s Control Panel manages its own Playthrough Saves and database tools.'));
        const [data,health] = await Promise.all([request('api/storage_tools.php?view=sizes'),
            request('api/storage_tools.php?view=health').then(result => result.health,error => ({error:error.message}))]);
        if (ticket !== generation) return;
        const summary = panel(); summary.classList.add('sm-summary');
        const total = health.error || health.total_bytes === null ? bytes(data.total) + (data.truncated ? '+' : '') : bytes(health.total_bytes);
        summary.append(metrics([['Databases',number(data.databases.length)+(data.truncated ? '+' : '')],['Total size',total],
            ...(health.error ? [] : healthMetrics(health))]));
        if (health.error) summary.append(note('Server health is unavailable: ' + health.error,'sm-error'));
        else if (health.warnings.length) {
            const warnings = el('div',null,'sm-warning'); health.warnings.forEach(text => warnings.append(el('p',text))); summary.append(warnings);
        }
        content.append(summary);
        content.append(closeGamesBanner());
        if (data.delete_fail_safe) content.append(note('The Distro product and custom-mod lists could not be read, so only Duplicate copies and dd_ test databases can be deleted.','sm-help'));
        if (data.truncated) content.append(note('Showing the 50 largest databases.'));
        if (data.databases.length) {
            // List every returned database; the shared table height cap would hide most of them.
            const list = table(['Database','Size','Actions'],data.databases.map(item=>[item.name,item.bytes === null ? 'No access' : bytes(item.bytes),databaseActions(item)]));
            list.classList.add('sm-table-wrap-full');
            content.append(list);
        }
        else content.append(note('No databases found.','sm-empty'));
        const shared = panel('Backups for the whole setup');
        shared.style.marginTop = '16px';
        shared.append(note('New automatic archives include every PostgreSQL database and server role. Inspect a backup before restoring it; scope is checked from the file.'),el('br'),link('Manage database backups','backups'));
        content.append(shared);
    }
    async function previewRestore(fields) {
        if (!fields.destination) {
            const select = el('select'); select.id = 'sm-restore-destination';
            [['chim','CHIM (Legacy)'],['dialectic','DIALECTIC']].forEach(([value,text]) => { const option=el('option',text);option.value=value;select.append(option); });
            const label=el('label','Destination if the file does not identify a database');label.htmlFor=select.id;
            const field=el('div',null,'sm-field');field.append(label,select,note('Connection markers and recognized filenames take precedence.'));
            openDialog('Inspect backup',[note(fields.filename || fields.backup?.name),field],[button('Inspect backup',()=>previewRestore({...fields,destination:select.value}),'sm-primary')]);
            return;
        }
        // A connection reset during a browser upload usually means the server rejected the request size.
        const upload=run=>run().catch(error=>{if(fields.backup&&error instanceof TypeError)throw new Error('The upload stopped before the server responded. Nothing was restored. For large backups, '+largeBackupHint);throw error;});
        const result = await perform(()=>upload(()=>action('preview_restore',fields)),false);
        if(!result?.preview)return;
        const preview=result.preview;
        confirmAction('Restore database backup','Replace '+preview.scope+' using “'+preview.filename+'” ('+bytes(preview.bytes)+'). Stop all affected games and servers first.',
            ()=>upload(()=>action('restore_backup',{...fields,preview_token:preview.token})),true,
            [note('Use only backups you trust. SQL backups contain commands that run on your database. This is not a game save.','sm-warning'),
             note('Restore is not all-or-nothing. If it fails, some databases may already have changed. Keep a current backup of every affected mod.','sm-warning')]);
    }
    function uploadBackup() {
        const form=el('form',null,'sm-form'), file=field('Backup file','backup','file','','Plain .sql only. The next step inspects which databases it contains.');
        file.input.accept='.sql';file.input.required=true;form.append(file.wrap);
        // Stop a doomed upload before it starts; the server repeats this check.
        const limit=Number(config.uploadLimit)||0;
        if(limit){const hint=note('Server upload limit: '+bytes(limit)+'. For larger backups, '+largeBackupHint);
            hint.id=file.input.id+'-limit';file.input.setAttribute('aria-describedby',file.input.getAttribute('aria-describedby')+' '+hint.id);file.wrap.append(hint);}
        const checkSize=()=>{const tooLarge=limit>0&&(file.input.files[0]?.size||0)>limit;
            file.input.setCustomValidity(tooLarge?'This file is larger than the server upload limit ('+bytes(limit)+'). Instead, '+largeBackupHint:'');
            if(tooLarge)file.input.setAttribute('aria-invalid','true');else file.input.removeAttribute('aria-invalid');return!tooLarge;};
        file.input.addEventListener('change',()=>{if(!checkSize())file.input.reportValidity();});
        form.addEventListener('submit',event=>{event.preventDefault();checkSize();if(form.reportValidity())previewRestore({source:'upload',backup:file.input.files[0]});});
        openDialog('Restore from a file',[form],[button('Inspect backup',()=>form.requestSubmit(),'sm-primary')]);
    }
    // Full-server recovery runs in a server-side worker; this page only reads its saved status.
    function recoveryAction(operation, fields = {}) {
        const body = new FormData();
        body.set('operation',operation); body.set('_sm_csrf',config.csrf); body.set('_sm_scope',scopeLabel);
        Object.entries(fields).forEach(([key,value]) => body.set(key,value));
        return request('api/cluster_recovery.php',{method:'POST',body});
    }
    function startRecovery(item) {
        confirmAction('Recover safely','Restore “'+item.filename+'” ('+bytes(item.size)+') into a separate, private PostgreSQL copy. The live database is not changed. Large backups can take hours; you can close this page.',
            ()=>recoveryAction('start',{source:item.source,filename:item.filename}),false,
            [note('Use only backups you trust: the SQL runs inside the private copy. Plan for at least 1.6 times the backup size plus 2 GB of free space; this is an estimate, not a guarantee. On Windows, the drive that holds the WSL virtual disk also needs that much free, because WSL can report far more space than Windows has.','sm-warning')]);
    }
    function commandBlock(text) {
        const wrap=el('div',null,'sm-command'), code=el('pre',text,'sm-result');
        wrap.append(code);
        if(navigator.clipboard)wrap.append(button('Copy command',()=>navigator.clipboard.writeText(text).then(()=>announce('Command copied.','sm-success'),()=>announce('Select the command and copy it manually.','sm-error'))));
        return wrap;
    }
    function recoveryLive(job) {
        const live=el('div',null,'sm-recovery-live');
        const verbs={staging:'Copied',verifying:'Checked',restoring:'SQL read'};
        if(job.progress?.total&&verbs[job.state])live.append(note(verbs[job.state]+': '+bytes(job.progress.done)+' of '+bytes(job.progress.total)+'.'
            +(job.state==='restoring'?' Index building can continue after all SQL is read.':'')));
        const elapsed=Math.max(0,Math.round(((job.finished||job.updated||0)-(job.started||0))/60));
        live.append(note((job.active?'Running for ':'Ran for ')+(elapsed>=60?Math.floor(elapsed/60)+' h ':'')+(elapsed%60)+' min. Last update '+date(job.updated*1000)+'.'));
        return live;
    }
    function recoveryPanel(data) {
        const box=panel('Safe full-server recovery'), job=data.job, pre=data.preflight;
        box.dataset.signature=job?[job.id,job.state,job.error,job.cancel_requested].join('|'):'none';
        if(!job){
            box.append(note('Use Recover safely on a full PostgreSQL backup below. It is restored into a separate, private PostgreSQL copy you can inspect before an administrator activates it. The live database is not changed.'));
            if(pre.problem)box.append(note(pre.problem,'sm-warning'),commandBlock(pre.setup_command));
            return box;
        }
        box.append(metrics([['Status',job.label],['Backup',job.filename||'Unknown',true],['Size',bytes(job.bytes)],['Started',date(job.started*1000)]]));
        const steps=el('ol',null,'sm-steps'), words={done:'Done',current:'In progress',stopped:'Stopped here',waiting:'Not started'};
        job.stages.forEach(stage=>{const item=el('li',null,'is-'+stage.status);item.append(el('span',stage.label),el('span',words[stage.status],'sm-muted'));
            if(stage.status==='current')item.setAttribute('aria-current','step');steps.append(item);});
        box.append(steps,recoveryLive(job));
        if(job.message)box.append(note(job.message));
        if(job.error)box.append(note(job.error,'sm-error'));
        if(job.products?.length){
            box.append(table(['Mod','Database','Events','Game time range'],job.products.map(item=>[item.label,item.database,
                !item.present?'Not in this backup':item.error||(item.eventlog===false?'No event log':number(item.events)),
                item.present&&item.events?(item.game_first||item.gamets_first||'—')+' to '+(item.game_last||item.gamets_last||'—'):'—'])));
            box.append(note('Recovered databases: '+job.databases.map(db=>db.name+' ('+bytes(db.bytes)+')').join(', ')+'.'));
        }
        if(job.activation_command){
            const steps=el('ol',null,'sm-help');
            ['Close every game and stop the mod servers.','In the Distro terminal, run this command and type the confirmation it shows:',
             'It stops PostgreSQL, keeps the current cluster as a folder named main.before-recovery-…, moves this copy into place and starts PostgreSQL. If the copy does not start, the original is put back.',
             'Check each mod server’s Playthrough Saves, then load the matching game save. The command prints a rollback command if you need to undo.'].forEach(text=>steps.append(el('li',text)));
            box.append(el('h4','Activate this copy (administrator)'),note('The Dashboard cannot replace the live cluster itself. Activation needs root access in the Distro terminal.'),steps,commandBlock(job.activation_command));
        }
        if(job.rollback_command)box.append(note('The previous cluster was kept. To undo the activation, an administrator can run:'),commandBlock(job.rollback_command));
        const actions=el('div',null,'sm-actions');
        if(job.active)actions.append(button(job.cancel_requested?'Cancelling…':'Cancel recovery',()=>confirmAction('Cancel recovery','Stop this recovery and its private PostgreSQL copy. The live database is not changed. Discard the attempt afterwards to free disk space.',
            ()=>recoveryAction('cancel',{job_id:job.id})),'sm-danger'));
        else actions.append(button(job.state==='ready'?'Discard recovered copy':'Discard attempt',()=>confirmAction('Discard recovery files','Delete the private copy and the protected backup copy from this attempt. The live database is not changed. If automatic cleanup already removed the original backup file, this deletes the last copy of it.',
            ()=>recoveryAction('discard',{job_id:job.id})),'sm-danger'));
        actions.lastChild.disabled=!!job.cancel_requested&&job.active;
        box.append(actions);
        return box;
    }
    // Poll only while a job is active, at a bounded interval. Unchanged state updates text without moving focus.
    function watchRecovery(host, ticket, delay = 5000) {
        clearTimeout(recoveryTimer);
        recoveryTimer=setTimeout(async()=>{
            if(ticket!==generation||!host.isConnected)return;
            if(busy)return watchRecovery(host,ticket,delay);
            try {
                const data=await request('api/cluster_recovery.php');
                if(ticket!==generation||!host.isConnected)return;
                const fresh=recoveryPanel(data);
                if(fresh.dataset.signature===host.firstChild?.dataset.signature&&data.job)host.querySelector('.sm-recovery-live')?.replaceWith(recoveryLive(data.job));
                else {host.replaceChildren(fresh);if(data.job)announce('Recovery: '+data.job.label+'.',data.job.state==='failed'?'sm-error':'');}
                if(data.job?.active)watchRecovery(host,ticket);
            } catch(error) {
                host.querySelector('.sm-recovery-live')?.replaceChildren(note('Could not check recovery status: '+error.message+' Retrying.','sm-error'));
                watchRecovery(host,ticket,Math.min(30000,delay*2));
            }
        },document.hidden?Math.max(delay,30000):delay);
    }
    async function backups(ticket) {
        const top = toolbar('Database backups','Back up the entire PostgreSQL server, including every database and server role. Game saves and server files are not included.',true);
        const actions=el('div',null,'sm-actions');
        actions.append(button('Export entire database',()=>confirmAction('Export entire database',
            'Download one SQL file containing every PostgreSQL database, all schemas, tables, Playthrough Saves and server roles. This includes databases for other mods and tests. Game saves and server files are not included.',
            ()=>action('export_backup'),false),'sm-primary'),button('Restore database backup',()=>uploadBackup()));
        top.append(actions);
        content.replaceChildren(top,note('Full PostgreSQL backups use Recover safely, which restores into a separate private PostgreSQL copy. The restore tool above is for older mod-only SQL backups.'));
        const [data,recovery]=await Promise.all([request('api/storage_tools.php?'+new URLSearchParams({view:'backups',q:search,offset})),
            request('api/cluster_recovery.php').catch(error=>({error:error.message}))]);
        if(ticket!==generation)return;
        const recoveryHost=el('div');
        if(recovery.error)recoveryHost.append(note('Recovery status is unavailable: '+recovery.error,'sm-error'));
        else {recoveryHost.append(recoveryPanel(recovery));if(recovery.job?.active)watchRecovery(recoveryHost,ticket);}
        content.append(recoveryHost);
        const box=panel('Automatic database backups'), form=el('form',null,'sm-form');
        const enabled=field('Create automatic backups','enabled','checkbox',data.automatic.enabled,'Off by default. New archives include every PostgreSQL database and server role, including other mods and test databases.');
        const keep=field('Backups to keep','keep','number',data.automatic.keep,'Old automatic backup files are removed as new backups are created. Pinned backups do not count.');
        keep.input.min=1;keep.input.max=10;keep.input.step=1;keep.input.required=true;
        const interval=el('div',null,'sm-field'), intervalSelect=el('select'), intervalLabel=el('label','Back up at most every');
        intervalSelect.id='sm-field-interval';intervalLabel.htmlFor=intervalSelect.id;
        [[0,'Every Dashboard open'],[6,'6 hours'],[12,'12 hours'],[24,'24 hours'],[168,'7 days']].forEach(([value,text])=>{const option=el('option',text);option.value=value;option.selected=value===data.automatic.interval_hours;intervalSelect.append(option);});
        interval.append(intervalLabel,intervalSelect,note('A backup is made when the Dashboard home page is next opened after this time has passed, and before a restore, Compact all or a database Compact. Never more often than every 10 minutes; the backup before a restore or Compact only waits those 10 minutes.'));
        const age=field('Delete automatic backups older than (days)','max_age_days','number',data.automatic.max_age_days,'0 keeps backups of any age. The newest backup and pinned backups are always kept.');
        age.input.min=0;age.input.max=3650;age.input.step=1;age.input.required=true;
        const row=el('div',null,'sm-grid sm-two');row.append(enabled.wrap,keep.wrap,interval,age.wrap);form.append(row,button('Save backup settings',()=>form.requestSubmit()));
        form.addEventListener('input',()=>dirty=true);
        form.addEventListener('submit',event=>{event.preventDefault();if(form.reportValidity())confirmAction('Save backup settings',
            (enabled.input.checked?'Enable automatic backups':'Disable automatic backups')+' and keep '+keep.input.value+' unpinned automatic archives'+(Number(age.input.value)>0?', none older than '+age.input.value+' days':'')+'. Lower limits can remove older backup files when the next archive is created.',
            ()=>action('save_backup_settings',{enabled:enabled.input.checked?'1':'0',keep:keep.input.value,interval_hours:intervalSelect.value,max_age_days:age.input.value}),false);});
        box.append(form);content.append(box);
        const list=data.backups;
        if(!list.items.length){content.append(note(search?'No backups match your search.':'No backup files found in the server’s backup folders.','sm-empty'));return;}
        content.append(table(['Backup file','Saved on','Size','Scope hint','Actions'],list.items.map(item=>{
            const name=el('div'), check=item.verification;
            name.append(el('div',item.filename,'sm-name'),note((item.source==='automatic'?(item.filename.startsWith('predelete_')?'Pre-delete backup':'Automatic archive'):'Server import folder')+(item.pinned?' · Pinned':'')));
            if(item.can_verify)name.append(note(check?(check.ok?'Verified ':'Verification failed ')+date(check.at*1000)+(check.ok?'':': '+check.detail):'Not verified',check&&!check.ok?'sm-help sm-error':'sm-help'));
            const fields={filename:item.filename,source:item.source}, actions=el('div',null,'sm-actions');
            if(item.can_restore !== false)actions.append(button('Restore',()=>previewRestore(fields)));
            else if(item.can_recover)actions.append(button('Recover safely',()=>startRecovery(item)));
            if(item.can_download)actions.append(button('Download',()=>perform(()=>action('download_backup',fields),false)));
            if(item.can_verify)actions.append(button('Verify',()=>perform(()=>action('verify_backup',fields))));
            if(item.can_pin)actions.append(button(item.pinned?'Unpin':'Pin',()=>perform(()=>action('pin_backup',{...fields,pinned:item.pinned?'0':'1'}))));
            if(item.can_delete)actions.append(button('Delete',()=>confirmAction('Delete backup file','Permanently delete “'+item.filename+'”'+(item.pinned?', a pinned backup':'')+'. This does not change the live database.',
                ()=>action('delete_backup',fields)),'sm-danger'));
            return[name,date(item.modified*1000),bytes(item.size),item.scope,actions];
        })),note('Scope hints come from filenames. Restore inspects the file contents before asking you to confirm.'),pager(list));
    }
    // Client sessions only, read once per load or Refresh. No polling.
    async function loadActivity(host) {
        host.replaceChildren(note('Loading activity…','sm-muted'));
        try {
            const data = await request('api/storage_tools.php?view=activity');
            if (!host.isConnected) return;
            if (!data.sessions.length) { host.replaceChildren(note('No other client sessions are connected.','sm-empty')); return; }
            const list = table(['Session','Client','State','In state','Query age','Query','Actions'],data.sessions.map(item => {
                const session = el('div'); session.append(el('div',item.database || '—','sm-name'),note('PID ' + item.pid + ' · ' + (item.user || '—') + (item.application ? ' · ' + item.application : '')));
                const state = el('div'); state.append(el('div',item.state || 'unknown'));
                if (item.long_running) state.append(el('strong','Running over 1 min','sm-error'));
                if (item.idle_in_transaction) state.append(el('strong','Idle in transaction over 1 min','sm-error'));
                const actions = el('div',null,'sm-actions');
                actions.append(button('Cancel query',() => confirmAction('Cancel query','Ask session ' + item.pid + ' (' + (item.database || 'no database') + ') to stop its current query. The session stays connected.',
                    () => action('cancel_backend',{pid:String(item.pid),backend_start:item.backend_start}))),
                    button('End session',() => confirmAction('End session','Disconnect session ' + item.pid + ' (' + (item.database || 'no database') + '). Its open transaction is rolled back, and the server or game that owns it may log errors or reconnect.',
                    () => action('terminate_backend',{pid:String(item.pid),backend_start:item.backend_start})),'sm-danger'));
                return [session,item.client,state,duration(item.state_seconds),duration(item.query_seconds),el('code',item.query || '','sm-query'),actions];
            }));
            list.querySelectorAll('tbody tr').forEach((row,i) => { const item = data.sessions[i]; if (item.long_running || item.idle_in_transaction) row.classList.add('sm-row-alert'); });
            host.replaceChildren(list);
            if (data.truncated) host.append(note('Showing the first 100 sessions.'));
        } catch (error) {
            if (host.isConnected) host.replaceChildren(note('Activity is unavailable: ' + error.message,'sm-error'));
        }
    }
    async function advanced() {
        content.replaceChildren(toolbar('Advanced','Maintenance for the whole PostgreSQL server. Stop the affected games before making database changes.'));
        const box=panel('Database tools'), actions=el('div',null,'sm-actions');
        actions.append(button('Compact all databases',()=>confirmAction('Compact all databases','Reclaim unused space in every Distro and mod database on the PostgreSQL server. This locks tables and can take a long time. A database with a table in use is skipped after 30 seconds. Stop every game and mod server first.',
            ()=>action('maintenance')),'sm-danger'));
        box.append(note('Maintenance can reclaim unused disk space. It does not choose or delete old events. Each mod server’s Control Panel has its own database repairs and version tools.'),closeGamesBanner(),actions);
        const activity=panel(), head=el('div',null,'sm-panel-title'), host=el('div');
        head.append(el('h3','Server activity'),button('Refresh activity',()=>loadActivity(host)));
        activity.append(head,note('Client sessions connected to PostgreSQL. Quoted values and passwords in queries are hidden. Highlighted rows have run, or stayed idle inside a transaction, for over a minute.'),host);
        content.append(box,activity);
        await loadActivity(host);
    }
    async function load() {
        const ticket=++generation;
        content.setAttribute('aria-busy','true');
        content.replaceChildren(note('Loading '+views[view].toLowerCase()+'…','sm-empty'));
        try {
            if(view==='overview')await overview(ticket);
            else if(view==='backups')await backups(ticket);
            else await advanced();
        } catch(error) {
            if(ticket===generation)content.append(note(error.message,'sm-error'),button('Try loading again',()=>load()));
        } finally { if(ticket===generation)content.setAttribute('aria-busy','false'); }
    }
    const tasks=document.getElementById('sm-tasks');
    Object.entries(views).forEach(([key,label])=>{
        const anchor=link(label,key,'sm-task'+(key===view?' is-active':''));
        if(key===view)anchor.setAttribute('aria-current','page');tasks.append(anchor);
    });
    document.getElementById('sm-refresh').addEventListener('click',()=>{
        if(busy)return;
        if(dirty)confirmAction('Discard unsaved settings','Reload the saved settings and discard your edits.',async()=>({ok:true,message:'Saved settings reloaded.'}),false);
        else {announce('');load();}
    });
    load();
})();
