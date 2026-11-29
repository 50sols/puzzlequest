'use strict';
(() => {
  const el = id => document.getElementById(id);
  const file = el('bulk-file'), check = el('bulk-preview'), install = el('bulk-import');
  const publish=el('bulk-publish'), publishQa=el('bulk-publish-qa'), publishConfirm=el('bulk-publish-confirm');
  const output = el('bulk-result'), approval = el('bulk-approval');
  const typed = el('bulk-world-confirm'), consent = el('bulk-draft-confirm');
  const updateBlock=el('bulk-existing-approval'), updateConsent=el('bulk-update-confirm');
  let verified = null;
  let blockedUntil = 0;
  let rateLimitTimer = null;
  function secondsRemaining() {
    return Math.max(0,Math.ceil((blockedUntil-Date.now())/1000));
  }
  function showCooldown(seconds) {
    blockedUntil=Date.now()+seconds*1000;
    if(rateLimitTimer!==null)clearTimeout(rateLimitTimer);
    check.disabled=true;
    install.disabled=true;
    if(publish)publish.disabled=true;
    rateLimitTimer=setTimeout(() => {
      rateLimitTimer=null;
      check.disabled=false;
      ready();
    },seconds*1000+250);
  }
  function reset() {
    verified=null;approval.hidden=true;install.disabled=true;
    updateBlock.hidden=true;updateConsent.checked=false;
    if(publish)publish.disabled=true;output.replaceChildren();
  }
  function message(s, error = false) {
    const p = document.createElement('p'); p.className = error ? 'error' : 'notice';
    p.textContent = s; output.append(p);
  }
  function ready() {
    const common=secondsRemaining()>0||!verified||typed.value.trim()!==verified.world.id
      ||(verified.existing_world&&!updateConsent.checked);
    install.disabled=common||!consent.checked;
    if(publish)publish.disabled=common||!publishQa.checked||!publishConfirm.checked;
  }
  file.addEventListener('change', reset);
  typed.addEventListener('input', ready); consent.addEventListener('change', ready);
  publishQa?.addEventListener('change',ready); publishConfirm?.addEventListener('change',ready);
  updateConsent.addEventListener('change',ready);
  async function request(mode) {
    if(secondsRemaining()>0)throw new Error('تم إيقاف الطلبات مؤقتًا لحماية السيرفر. حاول مجددًا بعد '+secondsRemaining()+' ثانية.');
    if (!file.files.length) throw new Error('اختر ملف ZIP أولًا.');
    const data = new FormData();
    data.append('mode', mode); data.append('bundle', file.files[0]);
    if(mode!=='preview'){
      data.append('expected_sha256',verified.sha256);
      data.append('confirm_world_id',typed.value.trim());
      if(verified.existing_world)data.append('update_existing',updateConsent.checked?'1':'0');
      if(mode==='import')data.append('draft_only',consent.checked?'1':'0');
      if(mode==='import_publish'){
        data.append('publish_qa',publishQa?.checked?'1':'0');
        data.append('publish_confirm',publishConfirm?.checked?'1':'0');
      }
    }
    const response = await fetch('/admin/visual-studio/bulk', {
      method: 'POST', credentials: 'same-origin', headers: {
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        'Accept': 'application/json'
      }, body: data
    });
    if(response.status===429) {
      const retryAfter=Number(response.headers.get('Retry-After'));
      const seconds=Number.isFinite(retryAfter)&&retryAfter>0?
        Math.ceil(retryAfter):60;
      showCooldown(seconds);
      throw new Error('عدد محاولات الفحص/الاستيراد تجاوز الحد الآمن. حاول مجددًا بعد '+seconds+' ثانية. لم يتم استيراد أي عالم من هذا الطلب.');
    }
    let body;
    try { body = await response.json(); }
    catch (_) { throw new Error('رد غير متوقع من السيرفر. راجع حدود PHP وحجم الملف.'); }
    if (!response.ok) throw new Error(body.errors ?
      Object.values(body.errors).flat().join(' — ') : (body.message || 'فشل الفحص.'));
    return body;
  }
  check.addEventListener('click', async () => {
    reset(); check.disabled = true; message('جارٍ فحص ZIP والـSHA-256 والبيانات…');
    try {
      const data = await request('preview'); output.replaceChildren(); verified = data;
      message('✓ ' + data.world.title.ar + ' / ' + data.world.title.en +
        ' — ' + data.levels.length + ' مرحلة — ' + data.images.length + ' صورة.');
      const list = document.createElement('ol');
      for (const level of data.levels) {
        const li = document.createElement('li');
        li.textContent = level.display_code + ' — ' + level.title.ar +
          ' / ' + level.title.en + ' — ' + level.piece_counts.join('/') + ' قطعة — ' + level.image;
        list.append(li);
      }
      output.append(list); message('SHA-256: ' + data.sha256); message(data.notice);
      updateBlock.hidden=!data.existing_world;
      if(data.existing_world)
        message('⚠️ تحديث عالم موجود: '+data.existing_levels+' مراحل مطابقة، '+data.new_levels+' مراحل جديدة.');
      if(data.position_reconciled)
        message('✓ ترتيب العالم على السيرفر '+data.effective_world_position+
          ' مختلف عن ZIP ('+data.requested_world_position+'). سيتم توحيد أكواد البازل تلقائيًا، مع الإبقاء على ترتيب السيرفر.');
      approval.hidden = false; ready();
    } catch (err) { reset(); message(err.message, true); }
    finally { check.disabled = secondsRemaining()>0; }
  });
  install.addEventListener('click', async () => {
    if (install.disabled || !verified ||
      !confirm(verified.existing_world
        ?'تأكيد: تحديث مراحل العالم الموجود كمسودات دون تغيير البازل المنشور؟'
        :'تأكيد: استيراد كل المراحل كمسودات فقط، دون نشر؟')) return;
    check.disabled = install.disabled = true; if(publish)publish.disabled=true;
    message('جارٍ فحص كل قطع البازل واستيراد المسودات…');
    try {
      const done = await request('import');
      verified = null; approval.hidden = true; output.replaceChildren();
      message('✓ '+(done.updated_existing?'تم تحديث':'تم استيراد')+' العالم ' + done.world_id + ' و' + done.levels +
        ' مرحلة و' + done.revisions.length + ' حزمة بازل.');
      const link = document.createElement('a');
      link.href = done.url; link.textContent = 'افتح العالم لمراجعة الصور ونشر المراحل بعد QA';
      output.append(link);
    } catch (err) { message(err.message, true); ready(); }
    finally { check.disabled = secondsRemaining()>0; }
  });
  if(publish)publish.addEventListener('click',async()=>{
    if(publish.disabled||!verified||
       !confirm(verified.existing_world
         ?'تأكيد: نشر إصدارات جديدة على العالم الموجود الآن؟ ستظل إصدارات اللاعبين القديمة محفوظة.'
         :'تأكيد النشر الفوري: هل تم اختبار كافة المراحل على جهاز فعلي وتوافق على إتاحتها للاعبين؟'))return;
    check.disabled=install.disabled=publish.disabled=true;
    message('جارٍ فحص واستيراد جميع الحزم ونشر المراحل والعالم…');
    try{
      const done=await request('import_publish');
      verified=null;approval.hidden=true;output.replaceChildren();
      message('✓ '+(done.updated_existing?'تم تحديث ونشر':'تم نشر')+' العالم '+done.world_id+' وتفعيل '+done.levels+' مرحلة بنجاح.');
      const remaining=done.revisions.filter(r=>r.state!=='published').length;
      if(remaining)message('حزم الصعوبة البديلة الجاهزة للمراجعة: '+remaining);
      const link=document.createElement('a');link.href=done.url;
      link.textContent='افتح العالم المنشور';output.append(link);
    }catch(err){message(err.message,true);ready();}
    finally{check.disabled=secondsRemaining()>0;}
  });
})();