#!/usr/bin/env python3
"""Disposable MariaDB package acceptance. Never point this at production."""
import hashlib, json, os, pathlib, re, subprocess, sys, tempfile, time, urllib.request, urllib.parse, http.cookiejar, zipfile, shutil, base64
from nacl.signing import SigningKey
ROOT=pathlib.Path(__file__).resolve().parents[2]
PROBE=ROOT/'.github/scripts/puzzlequest-package-probe.php'
HOST='127.0.0.1'
def check(ok, message):
    if not ok: raise RuntimeError(message)
def run(*args, **kwargs):
    return subprocess.run(args, check=True, **kwargs)
def sha(p):
    return hashlib.sha256(p.read_bytes()).hexdigest()
def call_probe(home, action, *args):
    result=run('php',str(PROBE),str(home/'puzzlequest_app'),action,*map(str,args),capture_output=True,text=True)
    return json.loads(result.stdout)
def install(home, archive, db, port, version):
    home.mkdir()
    with zipfile.ZipFile(archive) as z:
        check(z.testzip() is None,'Invalid setup archive')
        z.extractall(home)
    app=home/'puzzlequest_app'
    doc=home/'public_html/puzzlequest.50sols.com'
    router=home/'ci-router.php'
    router.write_text("""<?php
$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if($p==='/install/' || $p==='/install') {require $_SERVER['DOCUMENT_ROOT'].'/install/index.php';return;}
if(is_file($_SERVER['DOCUMENT_ROOT'].$p)&&$p!=='/index.php')return false;
$_SERVER['HTTPS']='on';
require $_SERVER['DOCUMENT_ROOT'].'/index.php';
""")
    log=open(home/'http.log','w')
    process=subprocess.Popen(['php','-S',f'{HOST}:{port}','-t',str(doc),str(router)],stdout=log,stderr=log)
    origin=f'http://{HOST}:{port}'
    browser=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def get(path, data=None):
        req=urllib.request.Request(origin+path,data=urllib.parse.urlencode(data).encode() if data else None)
        with browser.open(req,timeout=180) as response:return response.read()
    try:
        for _ in range(30):
            try: page=get('/install/').decode();break
            except OSError: time.sleep(1)
        else: raise RuntimeError('Installer web server unavailable')
        csrf=re.search(r'name="csrf" value="([^"]+)"',page)
        check(csrf is not None,'Installer did not expose session CSRF')
        claim=(app/'storage/app/private/install.key').read_text().strip()
        data=dict(csrf=csrf.group(1),install_key=claim,action='probe',url='https://puzzlequest.50sols.com',host=HOST,port=os.environ['PQ_DB_PORT'],database=db,username='pq_ci',password='pq_ci_test_only',admin_email='owner@example.invalid',admin_password='DisposableTest!2026')
        check(json.loads(get('/install/',data))['ok'],'Database probe failed')
        data['action']='install'
        get('/install/',data)
        check((app/'storage/installed.lock').is_file(),'Installer did not lock')
        check(not (app/'storage/app/private/install.key').exists(),'Claim not removed')
        check((app/'VERSION').read_text().strip()==version,'Wrong installed version')
        try: get('/install/');raise RuntimeError('Installer remains accessible')
        except urllib.error.HTTPError as e: check(e.code==404,'Unexpected installer lock response')
        check(json.loads(get('/api/v1/status'))['version']==version,'API reports wrong version')
        check(b'PuzzleQuest' in get('/admin/login'),'Admin login unavailable')
        return process,log,get
    except BaseException:
        process.terminate();process.wait(timeout=10);log.close()
        raise
def restore_failure(root, base_setup, update, public, bridge):
    failed=root/'failed'
    proc,log,get=install(failed,base_setup,'pq_failed',18083,'1.0.38')
    try:
        before=call_probe(failed,'prepare',public)
        check(call_probe(failed,'upgrade',bridge)['version']=='1.0.39','Bridge failed before recovery test')
        app=failed/'puzzlequest_app'
        before_env=sha(app/'.env')
        backup=root/'verified-recovery.zip'
        result=call_probe(failed,'fail_upgrade',update,backup)
        check(result['recovery_required'] and result['maintenance'],'Failed upgrade did not remain in recovery state')
        check(sha(app/'.env')==before_env,'Failed upgrade changed environment')
        check((app/'VERSION').read_text().strip()=='1.0.39','Failed update advanced version')
        recovered=root/'recovered'
        recovered.mkdir()
        with zipfile.ZipFile(base_setup) as z:z.extractall(recovered)
        recovered_app=recovered/'puzzlequest_app'
        recovered_web=recovered/'public_html/puzzlequest.50sols.com'
        with zipfile.ZipFile(backup) as z:
            check(z.testzip() is None,'Recovery archive damaged')
            metadata=json.loads(z.read('backup.json'))
            check(metadata['version']=='1.0.39','Wrong backup version')
            for entry in z.infolist():
                if not entry.filename.startswith('files/') or entry.is_dir():continue
                rel=pathlib.PurePosixPath(entry.filename.removeprefix('files/'))
                check(not rel.is_absolute() and '..' not in rel.parts,'Unsafe recovery destination')
                if rel.parts[0]=='public':target=recovered_web.joinpath(*rel.parts[1:])
                elif rel.parts[0]=='legacy-public':target=recovered_app.joinpath('public',*rel.parts[1:])
                else:target=recovered_app.joinpath(*rel.parts)
                target.parent.mkdir(parents=True,exist_ok=True)
                target.write_bytes(z.read(entry))
        env=(app/'.env').read_text()
        env,count=re.subn(r'^DB_DATABASE="pq_failed"$','DB_DATABASE="pq_recovery"',env,flags=re.M)
        check(count==1,'Recovery database not isolated')
        (recovered_app/'.env').write_text(env)
        (recovered_app/'.env').chmod(0o600)
        for relative in ['storage/installed.lock','storage/app/private/ci-upload-marker.txt']:
            target=recovered_app/relative;target.parent.mkdir(parents=True,exist_ok=True)
            shutil.copyfile(app/relative,target)
        (recovered_app/'VERSION').write_text('1.0.39\n')
        call_probe(recovered,'restore_db',backup)
        after=call_probe(recovered,'inspect',before['player_id'])
        check(after['profile']==before['profile'],'Recovered player/wallet/progress mismatch')
        check(after['settings']==before['settings'],'Recovered encrypted settings mismatch')
        check((recovered_app/'storage/app/private/ci-upload-marker.txt').read_text()=='preserve me','Recovered upload mismatch')
        print('PASS: injected mid-apply failure, recovery_required + maintenance, authenticated backup restored into isolated MariaDB and file tree; original version/data/settings verified.')
    finally:proc.terminate();proc.wait(timeout=10);log.close()
def exercise_new_scheduler(fresh, root, get):
    app=fresh/'puzzlequest_app'
    signer=SigningKey.generate()
    public=base64.b64encode(bytes(signer.verify_key)).decode()
    before=call_probe(fresh,'prepare',public)
    support=app/'storage/app/private/support'
    support.mkdir(parents=True,exist_ok=True)
    (support/'ci-upload.txt').write_text('private attachment')
    version=(app/'config/puzzlequest.php').read_text()
    target=version.replace("'version' => '1.0.40'","'version' => '1.0.41'")
    check(target!=version,'Cannot create isolated successor fixture')
    payload={'config/puzzlequest.php':target.encode(),'resources/ci-scheduler-marker.txt':b'CI only'}
    manifest={'product':'PuzzleQuest','schema_version':1,'deployment_layout':'cpanel_fixed_subdomain_v1',
              'version':'1.0.41','from_version':'1.0.40','php_min':'8.3.0',
              'files':{k:hashlib.sha256(v).hexdigest() for k,v in payload.items()},'migrations':[]}
    body=json.dumps(manifest,separators=(',',':')).encode()
    fixture=root/'ephemeral-queue-test.zip'
    with zipfile.ZipFile(fixture,'w',zipfile.ZIP_DEFLATED) as z:
        z.writestr('release.json',body)
        z.writestr('release.sig',base64.b64encode(signer.sign(body).signature))
        for k,v in payload.items():z.writestr('payload/'+k,v)
    result=call_probe(fresh,'queue_test',fixture,root/'differential-recovery.zip')
    check(result['installed'] and result['backup_verified'],'New scheduler/backup did not pass')
    check((app/'VERSION').read_text().strip()=='1.0.41','Queued fixture version wrong')
    check(json.loads(get('/api/v1/status'))['version']=='1.0.41','Queued update health failed')
    after=call_probe(fresh,'inspect',before['player_id'])
    check(after['profile']==before['profile'] and after['settings']==before['settings'],'Queued update changed player/settings')
    check((support/'ci-upload.txt').read_text()=='private attachment','Queued update changed private attachment')
    print('PASS: isolated ephemeral successor queued, duplicate refused, actual worker applies, new encrypted backup contains private support attachment, data preserved; fixture not published.')
    check(result.get('differential_verified'),'Differential reconstruction not verified')
    # A second ephemeral successor tests owner-confirmed phase recovery. It is
    # never an actual release/version change or a published artifact.
    next_payload={'resources/ci-resume-marker.txt':b'resume fixture'}
    next_manifest={'product':'PuzzleQuest','schema_version':1,'deployment_layout':'cpanel_fixed_subdomain_v1',
                   'version':'1.0.42','from_version':'1.0.41','php_min':'8.3.0',
                   'files':{k:hashlib.sha256(v).hexdigest() for k,v in next_payload.items()},'migrations':[]}
    next_body=json.dumps(next_manifest,separators=(',',':')).encode()
    next_fixture=root/'ephemeral-resume-test.zip'
    with zipfile.ZipFile(next_fixture,'w',zipfile.ZIP_DEFLATED) as z:
        z.writestr('release.json',next_body)
        z.writestr('release.sig',base64.b64encode(signer.sign(next_body).signature))
        for k,v in next_payload.items():z.writestr('payload/'+k,v)
    resumed=call_probe(fresh,'resume_test',next_fixture)
    check(resumed['resumed'] and resumed['version']=='1.0.42','Safe phase resume not verified')
    check(json.loads(get('/api/v1/status'))['version']=='1.0.42','Resume health failed')
    print('PASS: simulated interrupted file phase, explicit owner-authorized scheduler resume, uncertain migration rejected, finish checkpoint recovery; no production artifact.')
    return before

def force_kill_at(home, release_id, gate):
    """Terminate the actual PHP updater, not an artificial exception path."""
    app=home/'puzzlequest_app'
    signal=app/'storage/framework'/f'ci-kill-{release_id}-{gate}'
    log_path=home/f'kill-{gate}.log'
    with log_path.open('w') as log:
        child=subprocess.Popen(['php',str(PROBE),str(app),'kill_at',release_id,gate],stdout=log,stderr=log)
        try:
            deadline=time.monotonic()+300
            while not signal.is_file():
                if child.poll() is not None:
                    raise RuntimeError(f'Updater exited before kill gate {gate}: {log_path.read_text()[-3000:]}')
                if time.monotonic()>=deadline:
                    raise RuntimeError(f'Timed out waiting for kill gate {gate}')
                time.sleep(0.05)
            check(child.poll() is None,f'Updater exited before SIGKILL {gate}')
            child.kill()
            check(child.wait(timeout=10)==-9,f'Expected SIGKILL at {gate}')
        finally:
            if child.poll() is None:
                child.kill()
                child.wait(timeout=10)
    return call_probe(home,'kill_recover',release_id,gate)

def exercise_process_kill(fresh, root, get):
    app=fresh/'puzzlequest_app'
    key=SigningKey.generate()
    public=base64.b64encode(bytes(key.verify_key)).decode()
    # Preserve an existing player/settings snapshot without creating a second
    # progress row. The test-only key is stored through the CI probe.
    call_probe(fresh,'set_release_key',public)
    payload={'resources/ci-kill-marker.txt':b'force-kill fixture'}
    manifest={'product':'PuzzleQuest','schema_version':1,'deployment_layout':'cpanel_fixed_subdomain_v1',
              'version':'1.0.43','from_version':'1.0.42','php_min':'8.3.0',
              'files':{k:hashlib.sha256(v).hexdigest() for k,v in payload.items()},'migrations':[]}
    body=json.dumps(manifest,separators=(',',':')).encode()
    fixture=root/'ephemeral-kill-test.zip'
    with zipfile.ZipFile(fixture,'w',zipfile.ZIP_DEFLATED) as z:
        z.writestr('release.json',body)
        z.writestr('release.sig',base64.b64encode(key.sign(body).signature))
        for k,v in payload.items():z.writestr('payload/'+k,v)
    env=sha(app/'.env')
    for gate in ('pre_down','backup_active'):
        release=call_probe(fresh,'kill_prepare',fixture)
        result=force_kill_at(fresh,release['id'],gate)
        check(result['recovered'] and result['version']=='1.0.42',f'Pre-apply recovery failed: {gate}')
        check(json.loads(get('/api/v1/status'))['version']=='1.0.42','Pre-apply crash left web unavailable')
        check(not (app/'resources/ci-kill-marker.txt').exists(),'Pre-apply crash modified payload')
    release=call_probe(fresh,'kill_prepare',fixture)
    result=force_kill_at(fresh,release['id'],'backup_complete')
    check(result['recovery_available'],'Backup-complete recovery unavailable')
    # Explicit browser fallback continues from the real durable checkpoint;
    # terminate it once more, after version/DB checkpoint and before Artisan up.
    result=force_kill_at(fresh,release['id'],'complete')
    check(result['recovered'] and result['version']=='1.0.43','Finish recovery failed')
    check((app/'resources/ci-kill-marker.txt').read_bytes()==b'force-kill fixture','Resumed payload mismatch')
    check(sha(app/'.env')==env,'Forced termination changed APP_KEY/environment')
    check(json.loads(get('/api/v1/status'))['version']=='1.0.43','Recovered web unavailable')
    print('PASS: actual SIGKILL before maintenance, during backup, after verified backup, and after completed update; owner recovery with disabled Cron; no production artifact.')

def restore_differential(root, setup, fresh, expected):
    recovered=root/'recovered-differential'
    recovered.mkdir()
    with zipfile.ZipFile(setup) as z:
        z.extractall(recovered)
    app=recovered/'puzzlequest_app'
    web=recovered/'public_html/puzzlequest.50sols.com'
    archive=root/'differential-recovery.zip'
    with zipfile.ZipFile(archive) as z:
        check(z.testzip() is None,'Reconstructed differential archive corrupted')
        meta=json.loads(z.read('backup.json'))
        check(meta['kind']=='full' and meta['version']=='1.0.41','Wrong reconstructed snapshot')
        for entry in z.infolist():
            if entry.is_dir():continue
            rel=pathlib.PurePosixPath(entry.filename)
            check(not rel.is_absolute() and '..' not in rel.parts,'Unsafe differential recovery destination')
            if rel.parts[0]=='private':
                check(len(rel.parts)>2 and rel.parts[1] in ('support','world-categories'),'Unexpected private recovery entry')
                target=app.joinpath('storage','app','private',*rel.parts[1:])
            elif rel.parts[0]=='files':
                check(len(rel.parts)>1,'Invalid application recovery entry')
                if rel.parts[1]=='public':target=web.joinpath(*rel.parts[2:])
                elif rel.parts[1]=='legacy-public':target=app.joinpath('public',*rel.parts[2:])
                else:target=app.joinpath(*rel.parts[1:])
            else:continue
            target.parent.mkdir(parents=True,exist_ok=True)
            with z.open(entry) as source,target.open('wb') as destination:
                shutil.copyfileobj(source,destination,1024*1024)
    source=fresh/'puzzlequest_app'
    env,count=re.subn(r'^DB_DATABASE="pq_fresh"$','DB_DATABASE="pq_recovery"',(source/'.env').read_text(),flags=re.M)
    check(count==1,'Differential recovery database not isolated')
    (app/'.env').write_text(env)
    (app/'.env').chmod(0o600)
    (app/'VERSION').write_text('1.0.41\n')
    shutil.copyfile(source/'storage/installed.lock',app/'storage/installed.lock')
    check(call_probe(recovered,'reset_ci_recovery')['reset'],'Cannot reset disposable recovery database')
    check(call_probe(recovered,'restore_db',archive)['restored'],'Differential SQL restore failed')
    actual=call_probe(recovered,'inspect',expected['player_id'])
    check(actual['profile']==expected['profile'] and actual['settings']==expected['settings'],'Differential restored player/wallet/progress/settings mismatch')
    assets=web/'content/ci-backup-fixture'
    check((assets/'unchanged.txt').read_text()=='immutable asset','Inherited content not restored')
    check((assets/'changed.txt').read_text()=='new asset','Modified content not restored')
    check((assets/'new.txt').read_text()=='new only' and not (assets/'deleted.txt').exists(),'New/deleted content mismatch')
    private=app/'storage/app/private'
    check((private/'support/ci-upload.txt').read_text()=='private attachment','Support file not restored')
    check((private/'world-categories/ci-category.png').read_text()=='category image fixture','Category image not restored')
    print('PASS: differential backup restored into isolated MariaDB and filesystem; player/wallet/progress/settings and inherited/modified/new/deleted assets and private uploads verified.')

def migration_fixture(root, source, target, name, table, signer):
    # Disposable real, non-transactional MySQL DDL. Never installed or signed for production.
    migration = """<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        Schema::create('TABLE', function(Blueprint $table){$table->id();$table->string('marker');});
        DB::table('TABLE')->insert(['id'=>1,'marker'=>'once']);
    }
    public function down(): void { throw new RuntimeException('Forward-only CI migration'); }
};
""".replace('TABLE',table).encode()
    path='database/migrations/'+name+'.php'
    payload={path:migration}
    manifest={'product':'PuzzleQuest','schema_version':1,'deployment_layout':'cpanel_fixed_subdomain_v1',
              'version':target,'from_version':source,'php_min':'8.3.0',
              'files':{k:hashlib.sha256(v).hexdigest() for k,v in payload.items()},'migrations':[name+'.php']}
    body=json.dumps(manifest,separators=(',',':')).encode()
    fixture=root/f'ephemeral-migration-{target}.zip'
    with zipfile.ZipFile(fixture,'w',zipfile.ZIP_DEFLATED) as z:
        z.writestr('release.json',body)
        z.writestr('release.sig',base64.b64encode(signer.sign(body).signature))
        for k,v in payload.items():z.writestr('payload/'+k,v)
    return fixture

def restore_migration_snapshot(root, setup, source, target_name, expected, incident):
    recovered=root/target_name
    recovered.mkdir()
    with zipfile.ZipFile(setup) as z:z.extractall(recovered)
    app=recovered/'puzzlequest_app'
    web=recovered/'public_html/puzzlequest.50sols.com'
    archive=source/'migration-recovery.zip'
    check(sha(archive)==incident['plaintext_sha256'],'Restored archive does not match authenticated recovery export')
    with zipfile.ZipFile(archive) as z:
        check(z.testzip() is None,'Migration recovery archive damaged')
        check(json.loads(z.read('backup.json'))['version']=='1.0.44','Wrong pre-migration backup version')
        for entry in z.infolist():
            if entry.is_dir():continue
            rel=pathlib.PurePosixPath(entry.filename)
            check(not rel.is_absolute() and '..' not in rel.parts,'Unsafe recovery entry')
            if rel.parts[0]=='private':
                check(len(rel.parts)>2 and rel.parts[1] in ('support','world-categories'),'Unexpected private recovery entry')
                destination=app.joinpath('storage','app','private',*rel.parts[1:])
            elif rel.parts[0]=='files':
                if rel.parts[1]=='public':destination=web.joinpath(*rel.parts[2:])
                elif rel.parts[1]=='legacy-public':destination=app.joinpath('public',*rel.parts[2:])
                else:destination=app.joinpath(*rel.parts[1:])
            else:continue
            destination.parent.mkdir(parents=True,exist_ok=True)
            with z.open(entry) as src,destination.open('wb') as out:shutil.copyfileobj(src,out,1024*1024)
    original=source/'puzzlequest_app'
    env,count=re.subn(r'^DB_DATABASE="(?:pq_fresh|pq_recovery)"$', 'DB_DATABASE="pq_recovery"',(original/'.env').read_text(),flags=re.M)
    check(count==1,'Migration recovery database not isolated')
    (app/'.env').write_text(env)
    (app/'.env').chmod(0o600)
    (app/'VERSION').write_text('1.0.44\n')
    shutil.copyfile(original/'storage/installed.lock',app/'storage/installed.lock')
    check(call_probe(recovered,'reset_ci_recovery')['reset'],'Cannot reset isolated recovery DB')
    check(call_probe(recovered,'restore_db',archive)['restored'],'Migration backup SQL restore failed')
    restored=call_probe(recovered,'migration_restore_check',expected['player_id'])
    check(restored['profile']==expected['profile'] and restored['settings']==expected['settings'],'Migration recovery altered player/wallet/progress/settings')
    check((app/'storage/app/private/support/ci-upload.txt').read_text()=='private attachment','Migration recovery lost private upload')
    check(not (app/'database/migrations/2099_01_01_000002_ci_migration_interruption.php').exists(),'Failed migration file leaked into restored tree')
    return recovered

def exercise_migration_interruptions(root, setup, fresh, expected):
    signer=SigningKey.generate()
    public=base64.b64encode(bytes(signer.verify_key)).decode()
    call_probe(fresh,'set_release_key',public)
    good=migration_fixture(root,'1.0.43','1.0.44','2099_01_01_000001_ci_completed_migration','ci_completed_migration',signer)
    verified=call_probe(fresh,'kill_prepare',good)
    result=force_kill_at(fresh,verified['id'],'migrated')
    check(result['recovered'] and result['version']=='1.0.44','Completed migration did not resume safely')
    bad=migration_fixture(root,'1.0.44','1.0.45','2099_01_01_000002_ci_migration_interruption','ci_migration_interruption',signer)
    current=fresh
    next_verified=None
    for gate in ('migration_ddl','migration_recorded'):
        app=current/'puzzlequest_app'
        env=sha(app/'.env')
        verified=next_verified or call_probe(current,'kill_prepare',bad)
        result=force_kill_at(current,verified['id'],gate)
        check(result['isolated_required'] and result['version']=='1.0.44','Uncertain migration incorrectly completed')
        check(sha(app/'.env')==env,'Interrupted migration changed environment')
        current=restore_migration_snapshot(root,setup,current,'recovered-'+gate,expected,result)
        reconciliation=call_probe(current,'reconcile_restored_preapply',result['release_id'],result['archive_sha256'],bad)
        check(reconciliation['reconciled'] and reconciliation['blocked_before_reconciliation'],'Unsafe or incomplete isolated incident reconciliation')
        next_verified={'id':reconciliation['candidate_id']}
    print('PASS: authenticated pre-apply snapshot retained incident; real installer refused retry until isolated operator reconciled the exact restored row.')
    print('PASS: actual SIGKILL during non-transactional MariaDB DDL, after migration ledger insert before durable completion, and after durable migration completion; unsafe recovery refused, isolated DB/files restored twice, completed migration not rerun.')

def main():
    if os.environ.get('GITHUB_ACTIONS')!='true' or os.environ.get('PQ_DB_PORT')!='3306':
        raise RuntimeError('CI-only disposable database harness')
    setup,update,base_setup,bridge=map(lambda p:pathlib.Path(p).resolve(),sys.argv[1:5])
    public=os.environ['PUZZLEQUEST_UPDATE_PUBLIC_KEY_B64']
    with tempfile.TemporaryDirectory(prefix='pq-package-ci-') as tmp:
        root=pathlib.Path(tmp)
        fresh=root/'fresh'
        proc,log,get=install(fresh,setup,'pq_fresh',18081,'1.0.40')
        try:
            info=call_probe(fresh,'inspect')
            check(info['owner']==1 and info['worlds']>0 and info['levels']>0,'Missing initial seed/owner')
            differential_expected=exercise_new_scheduler(fresh,root,get)

            exercise_process_kill(fresh,root,get)
        finally: proc.terminate();proc.wait(timeout=10);log.close()
        old=root/'upgrade'
        proc,log,get=install(old,base_setup,'pq_upgrade',18082,'1.0.38')
        try:
            before=call_probe(old,'prepare',public)
            env=sha(old/'puzzlequest_app/.env')
            check(call_probe(old,'reject',update)['rejected'],'Final update accepted without required bridge')
            bridge_result=call_probe(old,'upgrade',bridge)
            check(bridge_result['installed'] and bridge_result['version']=='1.0.39' and bridge_result['backup_verified'],'Actual bridge failed')
            check(json.loads(get('/api/v1/status'))['version']=='1.0.39','Bridge API unavailable')
            mid=call_probe(old,'inspect',before['player_id'])
            check(mid['profile']==before['profile'] and mid['settings']==before['settings'],'Bridge changed player/settings')
            # Change a signed payload without changing its trusted manifest.
            corrupt=root/'tampered.zip'
            with zipfile.ZipFile(update) as src,zipfile.ZipFile(corrupt,'w',zipfile.ZIP_DEFLATED) as dest:
                modified=False
                for name in src.namelist():
                    data=src.read(name)
                    if name.startswith('payload/') and not name.endswith('/') and not modified:
                        data+=b'\n';modified=True
                    dest.writestr(name,data)
                check(modified,'No payload to tamper')
            check(call_probe(old,'reject',corrupt)['rejected'],'Tampered payload accepted')
            check((old/'puzzlequest_app/VERSION').read_text().strip()=='1.0.39','Rejection changed version')
            result=call_probe(old,'upgrade',update)
            check(result['installed'] and result['version']=='1.0.40' and result['backup_verified'],'Actual updater failed')
            with zipfile.ZipFile(update) as signed:
                manifest=json.loads(signed.read('release.json'))
                for name,digest in manifest['files'].items():
                    target=(old/'public_html/puzzlequest.50sols.com'/name[7:]) if name.startswith('public/') else (old/'puzzlequest_app'/name)
                    check(sha(target)==digest,'Installed signed payload differs: '+name)
            after=call_probe(old,'inspect',before['player_id'])
            check(before['profile']==after['profile'],'Player/wallet/progress changed')
            check(before['settings']==after['settings'],'Settings changed')
            check(sha(old/'puzzlequest_app/.env')==env,'Environment changed')
            check((old/'puzzlequest_app/storage/app/private/ci-upload-marker.txt').read_text()=='preserve me','Private upload changed')
            check(json.loads(get('/api/v1/status'))['version']=='1.0.40','Upgraded API unavailable')
            check(b'PuzzleQuest' in get('/admin/login'),'Upgraded admin unavailable')
        finally: proc.terminate();proc.wait(timeout=10);log.close()
        restore_failure(root,base_setup,update,public,bridge)
        restore_differential(root,setup,fresh,differential_expected)
        isolated=call_probe(fresh,'backup_schema_isolation')
        check(isolated['isolated'] and isolated['foreign_schema_unchanged'] and isolated['tables']>0,'Cross-schema backup regression')
        print('PASS: multiple visible MariaDB schemas with overlapping tables; backup contains only current database and leaves foreign data untouched.')
        exercise_migration_interruptions(root,setup,fresh,differential_expected)

    print('PASS: exact setup HTTP install, lock, seed, signed update via installed 1.0.39 updater, tamper rejection, authenticated backup readability, preserved data and web health. No production deployment.')
if __name__=='__main__':main()
