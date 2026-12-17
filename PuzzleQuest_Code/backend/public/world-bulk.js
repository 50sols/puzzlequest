'use strict';
(() => {
  const el = id => document.getElementById(id);
  const file = el('bulk-file'), check = el('bulk-preview'), install = el('bulk-import');
  const publish=el('bulk-publish'), publishQa=el('bulk-publish-qa'), publishConfirm=el('bulk-publish-confirm');
  const output = el('bulk-result'), approval = el('bulk-approval');
  const jobBox=el('bulk-job-status'), progress=el('bulk-progress'),
        progressText=el('bulk-progress-text'), resume=el('bulk-resume');
  let activeJob=null,processing=false;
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
    // Changing ZIP cancels the browser's selection, never the server-side job.
    activeJob=null;jobBox.hidden=true;resume.hidden=true;
  }
  function message(s, error = false) {
    const p = document.createElement('p'); p.className = error ? 'error' : 'notice';
    p.textContent = s; output.append(p);
  }
  function ready() {
    const common=processing||secondsRemaining()>0||!verified||!verified.job_id
      ||typed.value.trim()!==verified.world.id
      ||(verified.existing_world&&!updateConsent.checked);
    const livePublish=publish?.closest('.bulk-live-publish');
    if(livePublish)livePublish.hidden=verified?.package_type==='stage';
    install.disabled=common||!consent.checked;
    if(publish)publish.disabled=common||verified?.package_type==='stage'||!publishQa.checked||!publishConfirm.checked;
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
      message(data.package_type==='stage'?'✓ تم اكتشاف ZIP مرحلة منفردة':'✓ تم اكتشاف ZIP عالم كامل');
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
      if(data.existing_world&&data.package_type!=='stage')
        message('⚠️ تحديث عالم موجود: '+data.existing_levels+' مراحل مطابقة، '+data.new_levels+' مراحل جديدة.');
      if(data.position_reconciled)
        message(data.existing_world
          ? '✓ ترتيب العالم على السيرفر '+data.effective_world_position+
              ' مختلف عن ZIP ('+data.requested_world_position+'). سيتم توحيد أكواد البازل تلقائيًا، مع الإبقاء على ترتيب السيرفر.'
          : '✓ الترتيب '+data.requested_world_position+' مشغول بعالم آخر. تم تخصيص الترتيب '+data.effective_world_position+
              ' لهذا العالم الجديد وتعديل أكواد المراحل مؤقتًا. لن يتغير ترتيب أي عالم موجود أو ملف ZIP الأصلي.');
      approval.hidden = false; ready();
    } catch (err) { reset(); message(err.message, true); }
    finally { check.disabled = secondsRemaining()>0; }
  });
  async function postJob(url,values) {
    const data=new FormData();
    for(const [key,value] of Object.entries(values))data.append(key,String(value));
    let response;
    try{
      response=await fetch(url,{method:'POST',credentials:'same-origin',
        headers:{'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content,
          'Accept':'application/json'},body:data});
    }catch(_){
      throw new Error('انقطع اتصال المتصفح بالسيرفر أثناء إحدى الخطوات. افتح فحص الحالة واستكمال الاستيراد؛ لا ترفع ZIP مرة أخرى.');
    }
    if(response.status===429){
      const seconds=Number(response.headers.get('Retry-After'))||60;
      throw new Error('تم بلوغ حد الطلبات. استكمل بعد '+seconds+' ثانية.');
    }
    let body;
    try{body=await response.json();}
    catch(_){throw new Error('استجابة السيرفر غير مكتملة. استعلم عن حالة الاستيراد قبل إعادة المحاولة.');}
    if(!response.ok)throw new Error(body.errors?
      Object.values(body.errors).flat().join(' — '):(body.message||'تعذر استكمال الاستيراد'));
    return body;
  }
  async function getJob() {
    let response;
    try{response=await fetch('/admin/visual-studio/bulk/jobs/current',{
      credentials:'same-origin',headers:{'Accept':'application/json'},cache:'no-store'});}
    catch(_){throw new Error('تعذر الاتصال بالسيرفر لفحص حالة الاستيراد.');}
    if(!response.ok)throw new Error('تعذر استرجاع حالة الاستيراد، راجع تسجيل الدخول.');
    return response.json();
  }
  function reportProgress(job) {
    activeJob=job;jobBox.hidden=false;
    const percent=job.progress_percent||0;
    progress.value=percent;
    progressText.textContent=percent+'% — '+(job.phase==='done'?
      'اكتمل':job.completed_steps+' / '+job.total_steps+' خطوات');
  }
  async function continueJob(job) {
    if(processing)return;
    processing=true;resume.hidden=true;reportProgress(job);ready();
    try {
      while(job.phase==='working'){
        job=await postJob('/admin/visual-studio/bulk/jobs/'+job.job_id+'/advance',{});
        reportProgress(job);
      }
      if(job.phase!=='done')throw new Error('لم يبدأ الاستيراد بعد، تحقق من معاينة العالم.');
      verified=null;approval.hidden=true;output.replaceChildren();
      message('✓ '+(job.updated_existing?'تم تحديث':'تم استيراد')+' العالم '+
        job.world_id+'، '+job.level_count+' مراحل، '+
        (job.published?'تم نشرها بعد اعتماد QA.':'حُفظت كمسودات دون نشر.'));
      const link=document.createElement('a');link.href=job.url;
      link.textContent='فتح العالم في لوحة الإدارة';output.append(link);
    }catch(err){
      message(err.message,true);
      message('حالة المراحل محفوظة على السيرفر. اضغط «فحص الحالة واستكمال الاستيراد» دون إعادة رفع الملف.');
      resume.hidden=false;
    }finally{processing=false;ready();}
  }
  async function beginImport(mode){
    if(processing||!verified||!verified.job_id)return;
    const existing=!!verified.existing_world;
    const confirmation=mode==='import'
      ?(existing?'تحديث مراحل العالم الموجود كمسودات دون التأثير على النسخة المنشورة؟':
        'استيراد جميع المراحل كمسودات للمراجعة؟')
      :(existing?'تفعيل وتحديث العالم الحالي بعد اختبار مراحل ZIP على جهاز فعلي؟':
        'نشر العالم الجديد وكل مراحله للاعبين بعد تحقق QA؟');
    if(!confirm(confirmation))return;
    processing=true;resume.hidden=true;ready();
    try{
      const values={job_id:verified.job_id,mode,
        expected_sha256:verified.sha256,confirm_world_id:typed.value.trim()};
      if(existing)values.update_existing=updateConsent.checked?'1':'0';
      if(mode==='import')values.draft_only=consent.checked?'1':'0';
      else{values.publish_qa=publishQa?.checked?'1':'0';
        values.publish_confirm=publishConfirm?.checked?'1':'0';}
      const job=await postJob('/admin/visual-studio/bulk/jobs/begin',values);
      reportProgress(job);
      processing=false;
      await continueJob(job);
    }catch(err){
      processing=false;message(err.message,true);
      if(activeJob&&activeJob.phase==='working')resume.hidden=false;
      ready();
    }
  }
  install.addEventListener('click',()=>beginImport('import'));
  publish?.addEventListener('click',()=>beginImport('import_publish'));
  resume.addEventListener('click',async()=>{
    if(processing)return;
    resume.disabled=true;
    try{
      const job=await getJob();
      if(!job.job_id)throw new Error('لا يوجد استيراد محفوظ في هذه الجلسة.');
      reportProgress(job);
      if(job.phase==='working')await continueJob(job);
      else if(job.phase==='done')await continueJob(job);
      else message('الملف محفوظ على السيرفر. اختر استيراد المسودات أو النشر بعد تأكيد الشروط.');
    }catch(err){message(err.message,true);resume.hidden=false;}
    finally{resume.disabled=false;}
  });
  // Refreshing the browser does not discard an in-progress shared-hosting job.
  getJob().then(job=>{
    if(!job.job_id||!['working','done'].includes(job.phase))return;
    verified=job;typed.value=job.world.id;
    updateBlock.hidden=!job.existing_world;
    approval.hidden=job.phase!=='working';
    reportProgress(job);resume.hidden=false;ready();
    message('تم العثور على استيراد محفوظ. اضغط استكمال لمتابعة العملية من آخر مرحلة انتهت.');
  }).catch(()=>{});
})();