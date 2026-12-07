/* PuzzleQuest browser studio. UI controls manipulate draft data only. */
(() => {
  'use strict';
  const E=id=>document.getElementById(id);
  const data=JSON.parse(E('vs-data').content.textContent);
  const deepLink=new URLSearchParams(location.search);
  const worlds=data.worlds,levels=data.levels,docs=data.documents,media=data.media,revisions=data.revisions;
  document.querySelectorAll('form[data-confirm]').forEach(form=>{
    form.addEventListener('submit',event=>{
      if(!window.confirm(form.dataset.confirm))event.preventDefault();
    });
  });
  const image=id=>{
    const asset=media.find(a=>a.id===id);
    if(!asset || asset.available===false)return '';
    return id.startsWith('bundled/')
      ?'/admin/visual-studio/bundled?asset='+encodeURIComponent(id)
      :'/admin/visual-studio/media/'+encodeURIComponent(id);
  };
  const name=item=>(item?.title?.ar||item?.title?.en||item?.id||item?.slug||'بدون اسم');
  const option=(id,title)=>{const e=document.createElement('option');e.value=id;e.textContent=title;return e;};
  const clear=(node,label)=>{
    node.replaceChildren();
    if(label){const e=document.createElement('p');e.className='vs-empty';e.textContent=label;node.append(e);}
  };
  const selectOptions=(id,options,blank)=>{
    const e=E(id),selected=e.value;e.replaceChildren();
    if(blank!==null)e.append(option('',blank||'اختر'));
    for(const row of options)e.append(option(row.value,row.label));
    if(Array.from(e.options).some(x=>x.value===selected))e.value=selected;
  };
  const worldOptions=worlds.map(w=>({value:w.id,label:name(w)+' ('+w.id+')'}));
  const imageOptions=media.filter(a=>a.available!==false)
    .map(a=>({value:a.id,label:(a.label_ar||a.label_en||a.id.slice(0,25))+' · '+a.mime.replace('image/','')}));
  for(const id of ['scene-world','level-world'])
    selectOptions(id,worldOptions,null);
  // Only worlds with actual stages appear in the primary world picker.
  const stageWorldOptions=worldOptions.filter(w=>levels.some(l=>l.world_id===w.value));
  selectOptions('level-world-filter',stageWorldOptions,null);
  if(stageWorldOptions.some(w=>w.value===deepLink.get('world')))
    E('level-world-filter').value=deepLink.get('world');
  for(const id of ['scene-bg','scene-locked','scene-restored','art-cover','art-background','level-image'])
    selectOptions(id,imageOptions,'بدون صورة');

  // Native SELECT remains the submitted field; the visual picker adds thumbnails
  // without depending on browser-specific <option> image rendering.
  const imagePickers=new Map();
  const setupImagePicker=id=>{
    const select=E(id),host=select.closest('.vs-image-field');
    const trigger=host.querySelector('.vs-image-trigger');
    const popover=host.querySelector('.vs-image-popover');
    const search=host.querySelector('.vs-image-search');
    const results=host.querySelector('.vs-image-results');
    const thumb=host.querySelector('.vs-image-trigger-thumb');
    const title=host.querySelector('.vs-image-trigger-title');
    const close=()=>{popover.hidden=true;trigger.setAttribute('aria-expanded','false');};
    const refresh=()=>{
      const chosen=imageOptions.find(a=>a.value===select.value);
      const src=image(select.value);
      thumb.replaceChildren();
      if(src){
        const img=document.createElement('img');img.src=src;img.alt='';
        thumb.append(img);
      }else thumb.textContent='🖼️';
      title.textContent=chosen?.label||(select.value?'الصورة غير متاحة':'بدون صورة');
      trigger.title=title.textContent;
    };
    const render=()=>{
      results.replaceChildren();
      const query=search.value.trim().toLocaleLowerCase();
      const matches=imageOptions.filter(a=>!query||
        a.label.toLocaleLowerCase().includes(query)||
        a.value.toLocaleLowerCase().includes(query));
      const visible=matches.slice(0,72);
      if(!query)visible.unshift({value:'',label:'بدون صورة'});
      if(select.value&&!visible.some(a=>a.value===select.value)&&!query){
        const chosen=imageOptions.find(a=>a.value===select.value);
        if(chosen)visible.unshift(chosen);
      }
      for(const row of visible){
        const button=document.createElement('button');button.type='button';
        button.className='vs-image-option'+(row.value===select.value?' is-selected':'');
        button.setAttribute('aria-pressed',String(row.value===select.value));
        const preview=document.createElement('span');preview.className='vs-image-option-thumb';
        const src=image(row.value);
        if(src){const img=document.createElement('img');img.loading='lazy';img.alt='';img.src=src;preview.append(img);}
        else preview.textContent='🖼️';
        const label=document.createElement('span');label.textContent=row.label;
        button.append(preview,label);
        button.addEventListener('click',()=>{
          select.value=row.value;
          select.dispatchEvent(new Event('change',{bubbles:true}));
          close();trigger.focus();
        });
        results.append(button);
      }
      if(!visible.length){
        const empty=document.createElement('p');empty.className='vs-image-no-match';
        empty.textContent='لا توجد صور مطابقة للبحث';results.append(empty);
      }
      const remaining=matches.length-72;
      const count=host.querySelector('.vs-image-count');
      count.textContent=remaining>0?'نتائج أخرى: اكتب اسم الصورة لتضييق البحث':'';
    };
    trigger.addEventListener('click',()=>{
      if(!popover.hidden){close();return;}
      for(const other of imagePickers.values())other.close();
      popover.hidden=false;trigger.setAttribute('aria-expanded','true');
      search.value='';render();search.focus();
    });
    search.addEventListener('input',render);
    host.addEventListener('keydown',event=>{
      if(event.key==='Escape'&&!popover.hidden){event.preventDefault();close();trigger.focus();}
    });
    select.addEventListener('change',refresh);
    imagePickers.set(id,{close,refresh,host});
    host.classList.add('is-enhanced');
    refresh();
  };
  for(const id of ['art-cover','art-background','scene-locked','scene-restored','level-image'])setupImagePicker(id);
  document.addEventListener('click',event=>{
    for(const picker of imagePickers.values()){
      if(!picker.host.contains(event.target))picker.close();
    }
  });
  const panes=Array.from(document.querySelectorAll('.vs-pane'));
  const tabs=Array.from(document.querySelectorAll('.vs-tab'));
  const tab=which=>{
    panes.forEach(p=>p.classList.toggle('is-active',p.id==='pane-'+which));
    tabs.forEach(b=>{const active=b.dataset.tab===which;b.classList.toggle('is-active',active);b.setAttribute('aria-selected',String(active));});
    history.replaceState(null,'','#'+which);
  };
  tabs.forEach(b=>b.addEventListener('click',()=>tab(b.dataset.tab)));
  if(tabs.some(b=>b.dataset.tab===location.hash.slice(1)))tab(location.hash.slice(1));
  const listButton=(title,meta,onClick,selected)=>{
    const b=document.createElement('button');b.type='button';
    b.className='vs-item'+(selected?' is-selected':'');
    const span=document.createElement('span'),strong=document.createElement('strong');
    strong.textContent=title;
    const small=document.createElement('span');small.className='vs-small';small.textContent=meta;
    span.append(strong,small);b.append(span);
    b.addEventListener('click',onClick);return b;
  };
  let chosenWorld=null,chosenLevel=null,selectedRevision=null;
  let worldInfoDirty=false,worldArtDirty=false,starterDirty=false;

  // The activation request pins exactly the saved world-art draft and first
  // stage. Local edits cannot be smuggled into a published revision.
  const worldStarter=worldId=>levels.find(l=>l.world_id===worldId&&
    Number(l.position)===1&&!l.previous_level_id);
  const worldArtwork=worldId=>docs.find(d=>d.kind==='world_art'&&d.world_id===worldId);
  // Fill world-stage inputs only after choosing a different world or resetting.
  // Live publish-state updates MUST NOT discard input being typed.
  const hydrateWorldStarter=()=>{
    const w=chosenWorld,first=w?worldStarter(w.id):null;
    E('starter-level-id').value=first?.id||(w?'level_001_'+w.id:'');
    E('starter-level-code').value=first?.display_code||(w?String(w.position)+'-1':'');
    E('starter-level-ar').value=first?.title?.ar||'';
    E('starter-level-en').value=first?.title?.en||'';
  };
  const setWorldWorkflow=()=>{
    const w=chosenWorld,first=w?worldStarter(w.id):null;
    const art=w?worldArtwork(w.id):null;
    E('starter-world-id').value=w?.id||'';
    E('world-starter-save').disabled=!w;
    E('world-add-levels-link').href=w
      ?'/admin/visual-studio?tab=levels&world='+encodeURIComponent(w.id)+'#levels'
      :'/admin/visual-studio?tab=levels#levels';
    const id=E('starter-level-id'),code=E('starter-level-code');
    // Refresh readiness only; do not assign input.value on keypress.
    id.readOnly=Boolean(first);
    code.readOnly=Boolean(first);
    E('world-starter-state').textContent=first
      ?'✓ المرحلة الأولى مسجلة: '+first.display_code+
        (first.published?' · حزمة البازل منشورة':' · حزمة البازل لم تُنشر بعد')
      :'اختر اسمًا وكودًا للمرحلة الأولى واحفظهما لتتمكن من فتح العالم.';
    E('world-launch-id').value=w?.id||'';
    E('world-launch-first-level').value=first?.id||'';
    E('world-launch-art-id').value=art?.id||'';
    E('world-launch-art-revision').value=art?String(art.draft_revision):'';
    const payload=art?.draft_payload||{};
    const artReady=Boolean(art&&art.state!=='retired'&&
      payload.cover_asset_id&&payload.background_asset_id);
    const pending=Boolean(art?.has_pending_changes||!art?.live_revision);
    const alreadyLive=Boolean(w?.published&&art?.state==='published'&&!pending);
    const changed=worldInfoDirty||worldArtDirty||starterDirty;
    E('world-launch-button').disabled=!w||!first||!artReady||changed||alreadyLive;
    E('world-launch-status').textContent=!w
      ?'احفظ بيانات العالم أولًا.'
      :changed
        ?'⚠️ هناك تغييرات لم تُحفظ. احفظ اسم العالم والمرحلة والصورتين قبل الاعتماد.'
        :!first
          ?'سجّل اسم وكود المرحلة الأولى (ترتيب 1) أولًا.'
          :!artReady
            ?'احفظ مسودة الغلاف والخلفية أولًا. يجب اختيار الصورتين معًا.'
            :alreadyLive
              ?'✅ العالم وصورتاه منشوران بالفعل. يمكنك إضافة باقي المراحل من تبويب المراحل.'
              :first.published
                ?'✓ جاهز للاعتماد والنشر: المرحلة الأولى وحزمتها منشورتان.'
                :'✓ جاهز لإظهار العالم في التطبيق. المرحلة الأولى ستظل غير قابلة للعب حتى نشر ZIP البازل.';
    if(changed||!w||!first||!artReady){
      E('world-launch-qa').checked=false;
      E('world-launch-metadata').checked=false;
    }
  };
  const worldEdited=()=>{
    worldInfoDirty=Boolean(chosenWorld);
    E('world-launch-qa').checked=false;
    setWorldWorkflow();
  };
  const artEdited=()=>{
    worldArtDirty=true;
    E('world-launch-qa').checked=false;
    setWorldWorkflow();
  };
  const starterEdited=()=>{
    starterDirty=true;
    E('world-launch-qa').checked=false;
    setWorldWorkflow();
  };
  const selectWorldImage=(field,id)=>{
    const select=E(field);
    // Keep a previously saved asset ID even if its release file is missing.
    // The backend will reject publishing an unavailable asset, not erase it.
    if(id&&!Array.from(select.options).some(o=>o.value===id)){
      select.append(option(id,'⚠️ صورة مرتبطة غير متاحة · '+id));
    }
    select.value=id||'';
  };
  const paintArt=()=>{
    for(const [field,picture] of [['art-cover','world-cover-preview'],['art-background','world-bg-preview']]){
      const src=image(E(field).value);
      const preview=E(picture),empty=preview.nextElementSibling;
      preview.onerror=()=>{
        preview.removeAttribute('src');
        empty.textContent='تعذر تحميل الصورة من الخادم';
        empty.hidden=false;
      };
      if(src)preview.src=src;else preview.removeAttribute('src');
      preview.style.opacity=src?'1':'.35';
      empty.textContent=E(field).value
        ?'الصورة المرتبطة غير متاحة حاليًا'
        :'لم تُحدد صورة لهذا العالم بعد';
      empty.hidden=Boolean(src);
      imagePickers.get(field)?.refresh();
    }
  };
  // Published-world drag-and-drop changes only catalog display order. Stage
  // codes (world.position-N) and all immutable game revisions stay untouched.
  const orderList=E('world-order-list');
  if(orderList&&data.can_reorder_worlds){
    const save=E('world-order-save'),reset=E('world-order-reset'),status=E('world-order-status');
    let baseline=worlds.filter(w=>w.published).map(w=>w.id);
    let pending=[...baseline],dragging=null,busy=false;
    const dirty=()=>pending.some((id,i)=>id!==baseline[i]);
    const report=(message,error=false)=>{
      status.textContent=message;
      status.classList.toggle('is-error',error);
    };
    const render=()=>{
      orderList.replaceChildren();
      save.disabled=busy||!dirty();
      reset.disabled=busy||!dirty();
      for(const [index,id] of pending.entries()){
        const world=worlds.find(w=>w.id===id);
        if(!world)continue;
        const row=document.createElement('li');
        row.className='vs-order-row';row.draggable=!busy;row.dataset.worldId=id;
        const grip=document.createElement('span');grip.className='vs-order-grip';
        grip.setAttribute('aria-hidden','true');grip.textContent='⠿';
        const number=document.createElement('strong');number.className='vs-order-number';
        number.textContent=String(index+1);
        const title=document.createElement('span');title.className='vs-order-name';
        title.textContent=name(world);
        const code=document.createElement('code');code.textContent=id;
        const arrows=document.createElement('span');arrows.className='vs-order-arrows';
        const step=(delta)=>{
          const current=pending.indexOf(id),next=current+delta;
          if(next<0||next>=pending.length||busy)return;
          [pending[current],pending[next]]=[pending[next],pending[current]];
          report('الترتيب الجديد غير محفوظ بعد.');render();
          const moved=Array.from(orderList.querySelectorAll('li'))[next];
          moved?.querySelector('.vs-order-arrow')?.focus();
        };
        for(const [glyph,delta,label] of [['↑',-1,'رفع'],['↓',1,'خفض']]){
          const button=document.createElement('button');button.type='button';
          button.className='secondary vs-order-arrow';button.textContent=glyph;
          button.disabled=busy||index+delta<0||index+delta>=pending.length;
          button.setAttribute('aria-label',label+' ترتيب '+name(world));
          button.addEventListener('click',()=>step(delta));arrows.append(button);
        }
        row.append(grip,number,title,code,arrows);
        row.addEventListener('dragstart',event=>{
          if(busy){event.preventDefault();return;}
          dragging=id;row.classList.add('is-dragging');
          event.dataTransfer.effectAllowed='move';
          event.dataTransfer.setData('text/plain',id);
        });
        row.addEventListener('dragover',event=>{
          if(!dragging||dragging===id)return;
          event.preventDefault();event.dataTransfer.dropEffect='move';
          row.classList.add('is-drop-target');
        });
        row.addEventListener('dragleave',()=>row.classList.remove('is-drop-target'));
        row.addEventListener('drop',event=>{
          event.preventDefault();row.classList.remove('is-drop-target');
          if(!dragging||dragging===id)return;
          const moved=dragging;dragging=null;
          pending.splice(pending.indexOf(moved),1);
          const midpoint=row.getBoundingClientRect().top+row.getBoundingClientRect().height/2;
          pending.splice(pending.indexOf(id)+(event.clientY>midpoint?1:0),0,moved);
          report('الترتيب الجديد غير محفوظ بعد.');render();
        });
        row.addEventListener('dragend',()=>{
          dragging=null;
          orderList.querySelectorAll('li').forEach(item=>item.classList.remove('is-dragging','is-drop-target'));
        });
        orderList.append(row);
      }
      if(!pending.length)report('لا توجد عوالم منشورة لإعادة ترتيبها.');
    };
    reset.addEventListener('click',()=>{
      pending=[...baseline];report('تم إلغاء التغييرات غير المحفوظة.');render();
    });
    save.addEventListener('click',async()=>{
      if(busy||!dirty())return;
      if(!window.confirm('حفظ ترتيب ظهور العوالم المنشورة لجميع اللاعبين؟'))return;
      busy=true;report('جارٍ حفظ الترتيب على السيرفر…');render();
      try{
        const form=new FormData();
        form.append('_token',document.querySelector('meta[name="csrf-token"]').content);
        form.append('action','world_reorder');
        form.append('expected_revision',data.world_order_revision);
        pending.forEach((id,index)=>form.append('world_ids['+index+']',id));
        const response=await fetch('/admin/visual-studio',{
          method:'POST',credentials:'same-origin',
          headers:{'Accept':'application/json'},body:form,
        });
        const body=await response.json().catch(()=>({}));
        if(!response.ok)throw new Error(Object.values(body.errors||{}).flat().join(' — ')||
          body.message||'تعذر حفظ ترتيب العوالم.');
        if(!body.saved||!Array.isArray(body.world_ids))throw new Error('استجابة حفظ غير مكتملة.');
        baseline=[...body.world_ids];pending=[...baseline];
        data.world_order_revision=body.revision;
        const rank=new Map(baseline.map((id,index)=>[id,index]));
        worlds.sort((a,b)=>{
          if(Boolean(a.published)!==Boolean(b.published))return a.published?-1:1;
          const ai=rank.get(a.id)??Number.MAX_SAFE_INTEGER;
          const bi=rank.get(b.id)??Number.MAX_SAFE_INTEGER;
          return ai-bi||(a.position-b.position)||a.id.localeCompare(b.id);
        });
        worldsList();report('✓ تم حفظ ترتيب العوالم المنشورة، وسيظهر بالترتيب الجديد في كتالوج اللعبة.');
      }catch(error){
        report(error.message||'تعذر حفظ الترتيب. لم يتغير ترتيب العرض على السيرفر.',true);
      }finally{busy=false;render();}
    });
    render();
  }
  const worldsList=()=>{
    clear(E('world-list'),worlds.length?'':'لا توجد عوالم');
    for(const w of worlds)E('world-list').append(listButton(name(w),
      w.id+' · '+(w.published?'منشور':'مغلق'),()=>openWorld(w),chosenWorld?.id===w.id));
  };
  const openWorld=w=>{
    chosenWorld=w;
    E('world-id').value=w.id;E('world-id').readOnly=true;
    E('world-ar').value=w.title?.ar||'';E('world-en').value=w.title?.en||'';
    E('world-position').value=w.position;
    E('visibility-world-id').value=w.id;
    E('visibility-world-status').value=w.published?'1':'0';
    E('world-visibility-form').querySelector('button').disabled=false;
    const art=worldArtwork(w.id);
    E('art-doc-id').value=art?.id||'';E('art-revision').value=art?.draft_revision||1;
    E('art-slug').value=art?.slug||('world_'+w.id).slice(0,80);
    E('art-world').value=w.id;E('art-ar').value=w.title?.ar||w.id;
    E('art-en').value=w.title?.en||w.id;E('art-position').value=art?.position||w.position;
    // Use only this world's saved draft. When none exists, offer its exact
    // original bundled world illustration as a draft suggestion, never publish it.
    const worldCovers={
      green_valley:'green_valley.png',
      snow_land:'snow_land.png',
      desert_ruins:'desert_city.png',
    };
    const originalCover=worldCovers[w.id]
      ?'bundled/design/art/worlds/'+worldCovers[w.id]
      :'bundled/design/art/worlds/'+w.id+'.png';
    const suggestion=!art&&image(originalCover)?originalCover:'';
    selectWorldImage('art-cover',art?.draft_payload?.cover_asset_id||suggestion);
    selectWorldImage('art-background',art?.draft_payload?.background_asset_id||'');
    E('world-art-hint').textContent=art
      ?'صور هذا العالم · مسودة '+art.draft_revision+' / منشور '+art.live_revision
      :suggestion
        ?'الغلاف المقترح من أصول هذا العالم؛ اضغط حفظ مسودة الصور لاعتماد الاختيار في المسودة فقط.'
        :'لم تُحدد صور لهذا العالم بعد؛ اخترها من المكتبة واحفظ المسودة.';
    E('world-art-form').querySelector('button[type="submit"],button:not([type])').disabled=false;
    const url=new URL(location.href);
    url.searchParams.set('world',w.id);
    history.replaceState(null,'',url.pathname+url.search+url.hash);
    worldInfoDirty=false;worldArtDirty=false;starterDirty=false;
    hydrateWorldStarter();
    setWorldWorkflow();
    paintArt();worldsList();
  };
  E('new-world').addEventListener('click',()=>{
    chosenWorld=null;E('world-form').reset();E('world-id').readOnly=false;
    E('world-position').value=worlds.length+1;
    for(const id of ['art-doc-id','art-slug','art-world','art-ar','art-en']){
      E(id).value='';
    }
    E('art-cover').value='';E('art-background').value='';
    E('world-art-hint').textContent='احفظ العالم الجديد أولًا قبل اختيار صوره.';
    E('visibility-world-id').value='';
    E('world-visibility-form').querySelector('button').disabled=true;
    E('world-art-form').querySelector('button[type="submit"],button:not([type])').disabled=true;
    const url=new URL(location.href);url.searchParams.delete('world');
    history.replaceState(null,'',url.pathname+url.search+url.hash);
    worldInfoDirty=false;worldArtDirty=false;starterDirty=false;
    hydrateWorldStarter();
    setWorldWorkflow();
    paintArt();worldsList();E('world-id').focus();
  });
  E('art-cover').addEventListener('change',()=>{paintArt();artEdited();});
  E('art-background').addEventListener('change',()=>{paintArt();artEdited();});
  E('world-form').addEventListener('input',worldEdited);
  E('world-first-level-form').addEventListener('input',starterEdited);
  E('world-launch-form').addEventListener('submit',e=>{
    const first=chosenWorld&&worldStarter(chosenWorld.id);
    const art=chosenWorld&&worldArtwork(chosenWorld.id);
    if(!first||!art||worldInfoDirty||worldArtDirty||starterDirty||
      E('world-launch-art-id').value!==art.id||
      E('world-launch-art-revision').value!==String(art.draft_revision)){
      e.preventDefault();
      E('world-launch-status').textContent='يجب حفظ آخر تعديل للعالم والمرحلة والصورتين قبل النشر.';
    }
  });
  for(const [role,field] of [['cover','art-cover'],['background','art-background']]){
    const upload=E('world-'+role+'-upload'),button=E('world-'+role+'-upload-btn');
    button.addEventListener('click',async()=>{
      const file=upload.files?.[0],status=E('world-image-upload-status');
      if(!chosenWorld){status.textContent='احفظ العالم قبل رفع صورة إليه.';return;}
      if(!file){status.textContent='اختر الصورة أولًا من جهازك.';return;}
      if(file.size>8*1024*1024){status.textContent='الصورة أكبر من الحد المسموح: 8MB.';return;}
      button.disabled=true;status.textContent='جاري رفع الصورة وفحصها...';
      try{
        const form=new FormData();
        form.append('_token',document.querySelector('meta[name="csrf-token"]').content);
        form.append('action','media_upload');form.append('image',file);
        const res=await fetch('/admin/visual-studio',{
          method:'POST',body:form,credentials:'same-origin',
          headers:{'Accept':'application/json'},
        });
        const body=await res.json().catch(()=>({}));
        if(!res.ok)throw new Error(Object.values(body.errors||{}).flat().join(' · ')||
          body.message||('HTTP '+res.status));
        if(!body.id)throw new Error('استجابة رفع الصورة لم تتضمن المعرف.');
        media.unshift(body);
        imageOptions.unshift({value:body.id,label:(body.label_ar||file.name)+' · '+body.mime.replace('image/','')});
        for(const id of ['art-cover','art-background','scene-locked','scene-restored','level-image'])
          selectOptions(id,imageOptions,'بدون صورة');
        E(field).value=body.id;
        imagePickers.get(field)?.refresh();
        E(field).dispatchEvent(new Event('change',{bubbles:true}));
        status.textContent='✓ تم رفع صورة '+role+' واختيارها. احفظ مسودة الصور قبل اعتماد العالم.';
        upload.value='';
      }catch(error){status.textContent='تعذر رفع الصورة: '+error.message;}
      finally{button.disabled=false;}
    });
  }
  const initialWorld=worlds.find(w=>w.id===deepLink.get('world'))||worlds[0];
  if(initialWorld)openWorld(initialWorld);else worldsList();

  const relevantLevels=()=>levels.filter(l=>l.world_id===E('level-world-filter').value);
  const levelsList=()=>{
    const available=relevantLevels();
    clear(E('level-list'),available.length?'':'لا توجد مراحل في هذا العالم');
    for(const l of available)E('level-list').append(listButton(l.display_code+' · '+name(l),
      l.published?'منشور':'مسودة',()=>openLevel(l),chosenLevel?.id===l.id));
    const world=worlds.find(w=>w.id===E('level-world-filter').value);
    E('level-world-summary').textContent=world
      ?name(world)+' · '+available.length+' مرحلة':'لا توجد عوالم تحتوي مراحل بعد';
  };
  const levelPredecessors=()=>{
    const old=E('level-previous').value;
    selectOptions('level-previous',levels.filter(l=>l.world_id===E('level-world').value&&l.id!==E('level-id').value)
      .map(l=>({value:l.id,label:l.display_code+' · '+name(l)})),'بدون / المرحلة الأولى');
    E('level-previous').value=old;
  };
  let stageImageDirty=false;
  const levelArtFor=levelId=>docs.find(d=>d.kind==='level_art'&&
    d.draft_payload?.level_id===levelId);
  const refreshLevelImage=()=>{
    const stage=chosenLevel,doc=stage?levelArtFor(stage.id):null;
    E('level-image-level-id').value=stage?.id||'';
    E('level-image-doc-id').value=doc?.id||'';
    E('level-image-doc-revision').value=doc?String(doc.draft_revision):'';
    const selected=doc?.draft_payload?.image_asset_id||'';
    if(selected&&!Array.from(E('level-image').options).some(x=>x.value===selected))
      E('level-image').append(option(selected,'⚠️ الصورة المرتبطة غير متاحة'));
    E('level-image').value=selected;
    imagePickers.get('level-image')?.refresh();
    const preview=E('level-image-preview'),src=image(selected);
    if(src)preview.src=src;else preview.removeAttribute('src');
    preview.style.display=src?'block':'none';
    E('level-image-save-btn').disabled=!stage;
    E('publish-level-image-id').value=doc?.id||'';
    E('publish-level-image-revision').value=doc?String(doc.draft_revision):'';
    stageImageDirty=false;
    E('level-image-state').textContent=!stage
      ?'احفظ المرحلة أولًا.'
      :doc?'مسودة صورة المرحلة محفوظة (نسخة '+doc.draft_revision+
        '، منشورة '+doc.live_revision+'). تُنشر مع اعتماد حزمة البازل.'
        :'يمكنك اختيار ورفع صورة للمرحلة قبل اعتماد حزمة البازل.';
  };
  const onLevelImageEdit=()=>{
    stageImageDirty=true;
    E('level-image-state').textContent='الصورة تغيرت؛ احفظ المسودة قبل نشر حزمة البازل.';
    E('publish-level-btn').disabled=true;
  };
  const uploadStageImage=async()=>{
    const file=E('level-image-upload').files?.[0],button=E('level-image-upload-btn');
    const status=E('level-image-state');
    if(!chosenLevel){status.textContent='احفظ المرحلة أولًا.';return;}
    if(!file){status.textContent='اختر صورة من جهازك أولًا.';return;}
    if(file.size>8*1024*1024){status.textContent='الصورة أكبر من 8MB.';return;}
    button.disabled=true;status.textContent='يتم فحص ورفع صورة المرحلة...';
    try{
      const form=new FormData();
      form.append('_token',document.querySelector('meta[name="csrf-token"]').content);
      form.append('action','media_upload');form.append('image',file);
      const res=await fetch('/admin/visual-studio',{
        method:'POST',body:form,credentials:'same-origin',headers:{'Accept':'application/json'},
      });
      const body=await res.json().catch(()=>({}));
      if(!res.ok)throw new Error(Object.values(body.errors||{}).flat().join(' · ')||
        body.message||('HTTP '+res.status));
      if(!body.id)throw new Error('تعذر الحصول على معرف الصورة المرفوعة.');
      media.unshift(body);
      imageOptions.unshift({value:body.id,label:(body.label_ar||file.name)+' · '+body.mime.replace('image/','')});
      for(const id of ['art-cover','art-background','scene-locked','scene-restored','level-image'])
        selectOptions(id,imageOptions,'بدون صورة');
      E('level-image').value=body.id;
      E('level-image').dispatchEvent(new Event('change',{bubbles:true}));
      E('level-image-upload').value='';
      status.textContent='✓ تم رفع الصورة. اضغط حفظ مسودة صورة المرحلة قبل نشر البازل.';
    }catch(e){status.textContent='تعذر رفع الصورة: '+e.message;}
    finally{button.disabled=false;}
  };
  let pieceRequest=0;
  const resetRevision=()=>{
    selectedRevision=null;++pieceRequest;
    E('level-master').removeAttribute('src');
    E('level-image-caption').textContent='لا يوجد إصدار مطابق لهذا الاختيار';
    E('publish-revision-id').value='';
    E('publish-level-id').value='';
    E('publish-piece-count').value='';
    E('publish-device-qa').checked=false;
    E('publish-level-btn').disabled=true;
    E('level-delete-form').hidden=true;
    E('delete-revision-id').value='';
    E('delete-level-id').value='';
    E('delete-piece-count').value='';
    E('delete-confirmed').checked=false;
    E('delete-level-btn').disabled=true;
    E('selected-revision-info').textContent='ارفع حزمة جديدة أو اختر عدد قطع آخر.';
    E('level-piece-summary').textContent='لا توجد قطع للعرض';
    clear(E('level-pieces'),'لا توجد صور قطع للمعاينة');
  };
  const showRevision=async revision=>{
    const serial=++pieceRequest;
    selectedRevision=revision;
    E('level-revisions').querySelectorAll('[data-revision-id]').forEach(b=>{
      b.classList.toggle('is-selected',b.dataset.revisionId===revision.id);
    });
    E('level-master').src='/admin/visual-studio/master/'+encodeURIComponent(revision.id);
    E('level-image-caption').textContent=(revision.state==='published'?'منشور':'مسودة جاهزة')+
      ' · '+revision.piece_count+' قطعة · '+revision.level_id;
    E('publish-revision-id').value=revision.id;
    E('publish-level-id').value=chosenLevel.id;
    E('publish-piece-count').value=revision.piece_count;
    E('publish-device-qa').checked=false;
    E('publish-level-btn').disabled=revision.state!=='ready'||stageImageDirty;
    const mayDelete=Boolean(data.can_delete_revisions)&&revision.state==='ready'
      &&revision.id!==chosenLevel.active_revision_id;
    E('level-delete-form').hidden=!mayDelete;
    E('delete-revision-id').value=mayDelete?revision.id:'';
    E('delete-level-id').value=mayDelete?chosenLevel.id:'';
    E('delete-piece-count').value=mayDelete?revision.piece_count:'';
    E('delete-confirmed').checked=false;
    E('delete-level-btn').disabled=!mayDelete;
    E('selected-revision-info').textContent='الإصدار المحدد: '+revision.piece_count+
      ' قطعة · '+revision.state+' · '+revision.revision.slice(0,24)+
      (revision.state==='ready'?' · قابل للاعتماد بعد الاختبار':' · منشور بالفعل');
    clear(E('level-pieces'),'جاري جلب توزيع صور القطع...');
    E('level-piece-summary').textContent='معاينة الإصدار '+revision.revision;
    try{
      const response=await fetch('/admin/visual-studio/revision-assets/'+encodeURIComponent(revision.id),
        {credentials:'same-origin',headers:{'Accept':'application/json'}});
      if(!response.ok)throw new Error('HTTP '+response.status);
      const result=await response.json();
      if(serial!==pieceRequest)return;
      clear(E('level-pieces'),result.pieces.length?'':'لا توجد صور قطع متاحة لهذا الإصدار.');
      E('level-piece-summary').textContent='المرحلة '+result.level_id+' · '+result.piece_count+
        ' قطعة · '+result.state+' (المعاينة للإدارة فقط)';
      for(const piece of result.pieces){
        const card=document.createElement('figure');
        const img=document.createElement('img');
        img.loading='lazy';img.alt='قطعة '+piece.id;
        img.src='/admin/visual-studio/piece/'+encodeURIComponent(revision.id)+'/'+piece.path;
        const label=document.createElement('figcaption');label.textContent=piece.id;
        card.append(img,label);E('level-pieces').append(card);
      }
    }catch(error){
      if(serial===pieceRequest)clear(E('level-pieces'),'تعذر تحميل صور قطع الإصدار: '+error.message);
    }
  };
  const renderRevisions=preferredId=>{
    const size=E('level-piece-filter').value;
    const list=revisions.filter(r=>r.level_id===chosenLevel?.id&&(!size||String(r.piece_count)===size));
    clear(E('level-revisions'),list.length?'':'لا توجد حزمة لهذا العدد من القطع');
    for(const rev of list){
      const btn=listButton((rev.state==='published'?'✅ منشور':'🟠 جاهز')+' · '+rev.piece_count+' قطعة',
        rev.revision.slice(0,25),()=>showRevision(rev),false);
      btn.dataset.revisionId=rev.id;E('level-revisions').append(btn);
    }
    if(!list.length){resetRevision();return;}
    showRevision(list.find(r=>r.id===preferredId)||
      list.find(r=>r.id===chosenLevel?.active_revision_id)||list[0]);
  };
  const openLevel=(l,revisionId=null)=>{
    chosenLevel=l;
    E('level-world-filter').value=l.world_id;
    E('level-id').value=l.id;E('level-id').readOnly=true;
    E('level-world').value=l.world_id;E('level-code').value=l.display_code;E('level-code').readOnly=true;
    E('level-ar').value=l.title?.ar||'';E('level-en').value=l.title?.en||'';
    E('level-position').value=l.position;
    E('unpublish-level-id').value=l.id;
    E('level-hide-form').querySelector('button').disabled=!l.published;
    E('upload-level-id').value=l.id;E('upload-world-id').value=l.world_id;
    E('upload-level-button').disabled=false;
    levelPredecessors();E('level-previous').value=l.previous_level_id||'';
    refreshLevelImage();
    const selected=revisions.find(r=>r.id===revisionId&&r.level_id===l.id);
    E('level-piece-filter').value=selected?String(selected.piece_count):'';
    renderRevisions(revisionId);
    levelsList();
  };
  E('level-world-filter').addEventListener('change',()=>{
    const first=relevantLevels()[0];
    if(first)openLevel(first);
    else{chosenLevel=null;resetRevision();levelsList();}
  });
  E('level-piece-filter').addEventListener('change',()=>renderRevisions(null));
  E('level-world').addEventListener('change',levelPredecessors);
  E('level-image').addEventListener('change',()=>{
    imagePickers.get('level-image')?.refresh();
    const src=image(E('level-image').value),preview=E('level-image-preview');
    if(src)preview.src=src;else preview.removeAttribute('src');
    preview.style.display=src?'block':'none';
    onLevelImageEdit();
  });
  E('level-image-upload-btn').addEventListener('click',uploadStageImage);
  E('level-image-form').addEventListener('submit',e=>{
    if(!chosenLevel||!E('level-image').value){e.preventDefault();
      E('level-image-state').textContent='اختر صورة لمرحلة محفوظة أولًا.';}
  });
  E('new-level').addEventListener('click',()=>{
    chosenLevel=null;E('level-form').reset();E('level-id').readOnly=false;E('level-code').readOnly=false;
    E('level-world').value=E('level-world-filter').value||worlds[0]?.id||'';
    const position=levels.filter(l=>l.world_id===E('level-world').value).length+1;
    const w=worlds.find(w=>w.id===E('level-world').value);
    E('level-position').value=position;E('level-code').value=(w?.position||1)+'-'+position;
    E('unpublish-level-id').value='';E('upload-level-id').value='';E('upload-world-id').value='';
    E('upload-level-button').disabled=true;
    E('level-hide-form').querySelector('button').disabled=true;
    resetRevision();refreshLevelImage();levelPredecessors();levelsList();E('level-id').focus();
  });
  const opening=levels.find(l=>l.id===deepLink.get('level'))||
    relevantLevels()[0]||levels[0];
  if(opening)openLevel(opening,deepLink.get('revision'));
  else{resetRevision();refreshLevelImage();levelsList();E('upload-level-button').disabled=true;}

  // Preview metadata only, through an authenticated CSRF-protected request.
  // The full Content::validate quality gate still runs during actual import.
  const uploadForm=E('level-upload-form'),uploadFile=E('upload-level-archive');
  const uploadSize=E('upload-piece-count'),uploadStatus=E('upload-probe-status');
  let probeSerial=0,probed=null;
  const checkUploadMatch=()=>{
    if(!probed)return;
    const match=chosenLevel?.id===probed.level_id&&chosenLevel?.world_id===probed.world_id&&
      (uploadSize.value==='auto'||Number(uploadSize.value)===probed.piece_count);
    uploadStatus.classList.toggle('is-error',!match);
    uploadStatus.textContent=(match?'✅ حزمة مطابقة: ':'⛔ عدد القطع أو المرحلة غير مطابق: ')+
      probed.display_code+' · '+(probed.title?.ar||probed.level_id)+' · '+probed.piece_count+' قطعة';
    E('upload-level-button').disabled=!match;
  };
  uploadSize.addEventListener('change',checkUploadMatch);
  uploadFile.addEventListener('change',async()=>{
    const serial=++probeSerial;probed=null;
    if(!uploadFile.files.length){
      uploadStatus.textContent='اختر حزمة ZIP للفحص';return;
    }
    uploadStatus.classList.remove('is-error');
    uploadStatus.textContent='جارٍ اكتشاف العالم والمرحلة وعدد القطع من الحزمة...';
    E('upload-level-button').disabled=true;
    const body=new FormData();
    body.append('_token',document.querySelector('meta[name="csrf-token"]').content);
    body.append('action','content_probe');
    body.append('archive',uploadFile.files[0]);
    try{
      const response=await fetch('/admin/visual-studio',{
        method:'POST',body,credentials:'same-origin',headers:{'Accept':'application/json'},
      });
      const result=await response.json();
      if(serial!==probeSerial)return;
      if(!response.ok)throw new Error(result.errors?.archive?.[0]||'تعذر فحص ZIP: HTTP '+response.status);
      const matching=levels.find(l=>l.id===result.level_id&&l.world_id===result.world_id);
      if(!matching)throw new Error('المرحلة الموجودة في الحزمة غير مسجلة في لوحة الإدارة');
      probed=result;
      openLevel(matching);
      uploadSize.value=String(result.piece_count);
      checkUploadMatch();
    }catch(error){
      if(serial!==probeSerial)return;
      uploadStatus.classList.add('is-error');uploadStatus.textContent='⛔ '+error.message;
      E('upload-level-button').disabled=true;
    }
  });
  uploadForm.addEventListener('submit',event=>{
    if(!chosenLevel||!uploadFile.files.length||!E('upload-level-id').value){
      event.preventDefault();uploadStatus.textContent='اختر مرحلة مسجلة وحزمة ZIP صالحة.';return;
    }
    if(probed && (probed.level_id!==chosenLevel.id||
      (uploadSize.value!=='auto'&&Number(uploadSize.value)!==probed.piece_count))){
      event.preventDefault();checkUploadMatch();
    }
  });
  const mediaCard=(a,click)=>{
    const b=document.createElement('button');b.type='button';b.className='vs-media-card';
    const img=document.createElement('img');
    const source=image(a.id);
    if(source)img.src=source;
    img.loading='lazy';img.alt='صورة '+(a.label_ar||a.id);
    const caption=document.createElement('small');caption.textContent=a.label_ar||a.label_en||a.id.slice(0,12);
    const size=document.createElement('span');size.className='vs-size';
    size.textContent=a.source==='flutter_bundle'
      ?'Flutter · '+(a.available?'جاهزة':'غير موجودة في إصدار الاستضافة')
      :a.width+'×'+a.height+' '+a.mime.replace('image/','');
    b.append(img,caption,size);b.addEventListener('click',click);return b;
  };
  const groupSelect=E('asset-group');
  const groups=[...new Set(media.map(a=>a.group||'uploaded'))].sort();
  groupSelect.replaceChildren(option('','كل المجموعات'));
  for(const g of groups)groupSelect.append(option(g,g==='uploaded'?'الصور المرفوعة':g));
  const assetGrid=()=>{
    const q=E('asset-search').value.trim().toLowerCase();
    const group=groupSelect.value;
    const assets=media.filter(a=>(!group||(a.group||'uploaded')===group)&&
      (!q||a.id.includes(q)||a.mime.includes(q)||
      (a.label_ar||'').toLowerCase().includes(q)||(a.label_en||'').toLowerCase().includes(q)));
    clear(E('asset-grid'),assets.length?'':'ارفع أول صورة لإظهارها هنا');
    for(const a of assets)E('asset-grid').append(mediaCard(a,()=>{
      E('asset-label-id').value=a.id;
      E('asset-label-ar').value=a.label_ar||'';
      E('asset-label-en').value=a.label_en||'';
      E('asset-label-status').textContent='الصورة المختارة: '+a.id;
      E('asset-label-ar').focus();
    }));
    clear(E('building-gallery'),media.length?'':'اختر صور مبانٍ من مكتبة الصور');
    const buildingNames=new Map(docs.filter(d=>d.kind==='village_item')
      .map(d=>[d.draft_payload?.image_asset_id,name(d)]));
    const palette=media.filter(a=>a.available!==false &&
      (a.source!=='flutter_bundle'||a.id.includes('/buildings/')||
       a.id.includes('/backgrounds/')||
       a.id==='bundled/images/cottage.png'||
       a.id==='bundled/images/windmill.png'));
    for(const a of palette){
      const card=mediaCard(a,()=>addObject(a.id));
      if(buildingNames.has(a.id))card.title=buildingNames.get(a.id);
      E('building-gallery').append(card);
    }
  };
  E('asset-search').addEventListener('input',assetGrid);
  groupSelect.addEventListener('change',assetGrid);
  assetGrid();

  // Named building templates are saved through the same draft-first
  // StudioDocuments service as scenes, never to a player wallet table.
  const items=docs.filter(d=>d.kind==='village_item');
  selectOptions('item-world',worldOptions,'كل العوالم');
  selectOptions('item-image',imageOptions,'اختر صورة المبنى');
  const itemPicker=E('item-picker');
  for(const d of items)itemPicker.append(option(d.id,name(d)+' · '+d.slug));
  const itemPreview=()=>{
    const src=image(E('item-image').value);
    if(src)E('item-image-preview').src=src;
    else E('item-image-preview').removeAttribute('src');
  };
  const openItem=d=>{
    E('item-id').value=d?.id||'';E('item-revision').value=d?.draft_revision||1;
    E('item-slug').value=d?.slug||'';E('item-slug').readOnly=!!d;
    E('item-world').value=d?.world_id||'';
    E('item-ar').value=d?.title?.ar||'';E('item-en').value=d?.title?.en||'';
    E('item-position').value=d?.position||items.length+1;
    E('item-image').value=d?.draft_payload?.image_asset_id||'';
    itemPreview();
  };
  itemPicker.addEventListener('change',()=>openItem(items.find(d=>d.id===itemPicker.value)||null));
  E('item-image').addEventListener('change',itemPreview);
  openItem(null);

  // WYSIWYG comparison uses the same immutable published snapshot returned
  // by StudioDocuments::serialize. No POST is performed by the preview.
  const comparable=docs.filter(d=>d.kind==='village_scene'||d.kind==='world_art');
  const compare=E('compare-picker');
  for(const d of comparable)compare.append(option(d.id,name(d)+' · '+d.kind));
  const mini=(target,payload)=>{
    const host=E(target);host.replaceChildren();
    if(!payload){host.textContent='لم يُنشر هذا المحتوى بعد';return;}
    const scene=payload.payload||payload;
    host.style.backgroundImage='none';
    if(scene.mode==='restoration_map'){
      const dark=image(scene.locked_asset_id),bright=image(scene.restored_asset_id);
      if(!dark){host.textContent='صورة القرية المطفية غير متاحة';return;}
      const sourceMedia=media.find(a=>a.id===scene.locked_asset_id);
      if(sourceMedia?.width&&sourceMedia?.height)
        host.style.aspectRatio=String(sourceMedia.width)+' / '+String(sourceMedia.height);
      const img=document.createElement('img');img.src=dark;img.alt='القرية قبل الترميم';
      img.className='vs-mini-panorama-img';host.append(img);
      const all=E('scene-preview-mode').value==='all';
      const partial=E('scene-preview-mode').value==='restored';
      const count=Number(E('scene-preview-progress').value)||0;
      for(const [i,zone] of (scene.zones||[]).entries()){
        if(!bright||!(all||(partial&&i<count)))continue;
        const light=document.createElement('img');light.src=bright;light.alt='';
        light.className='vs-mini-panorama-img';
        light.style.clipPath='polygon('+zone.polygon.map(p=>
          (p[0]*100)+'% '+(p[1]*100)+'%').join(', ')+')';
        host.append(light);
      }
      return;
    }
    host.style.aspectRatio='4 / 3';
    const source=image(scene.background_asset_id||scene.cover_asset_id);
    host.style.backgroundImage=source?'url("'+source+'")':'none';
    if(!source)host.textContent='لا توجد خلفية محددة';
    for(const o of Array.isArray(scene.objects)?scene.objects:[]){
      const src=image(o.asset_id);if(!src)continue;
      const icon=document.createElement('img');icon.src=src;icon.alt='مبنى';
      icon.style.position='absolute';icon.style.width='14%';
      icon.style.left=(Math.min(1,Math.max(0,Number(o.x||0)))*100)+'%';
      icon.style.top=(Math.min(1,Math.max(0,Number(o.y||0)))*100)+'%';
      icon.style.transform='translate(-50%,-50%) scale('+Math.min(4,Math.max(.1,Number(o.scale||1)))+')';
      icon.style.zIndex=String((Number(o.z)||0)+101);
      host.append(icon);
    }
  };
  const showCompare=()=>{
    const d=comparable.find(d=>d.id===compare.value);
    mini('compare-draft',d?.draft_payload||null);
    mini('compare-live',d?.published_payload?.payload||null);
  };
  compare.addEventListener('change',showCompare);
  E('scene-preview-progress').addEventListener('input',showCompare);
  E('scene-preview-mode').addEventListener('change',showCompare);
  if(comparable.length){compare.value=comparable[0].id;showCompare();}
  let activeScene=null,placed=[],selection=null;
  // Only a server-saved draft revision can be published. Editing the stage
  // geometry, photos or metadata immediately invalidates the local approval
  // button until Save Draft reloads the new immutable draft revision.
  let sceneDirty=false;
  const refreshVillagePublish=()=>{
    const saved=Boolean(activeScene?.id&&activeScene?.state!=='retired');
    const alreadyLive=saved&&activeScene.live_revision>0&&!activeScene.has_pending_changes;
    E('village-publish-id').value=saved?activeScene.id:'';
    E('village-publish-revision').value=saved?String(activeScene.draft_revision):'';
    E('village-publish-button').disabled=!saved||sceneDirty||alreadyLive;
    const message=!saved
      ?'احفظ مسودة القرية أولًا لتظهر إمكانية اعتمادها ونشرها.'
      :sceneDirty
        ?'⚠️ عندك تغييرات لم تُحفظ. احفظ المسودة أولًا ثم راجعها قبل النشر.'
        :alreadyLive
          ?'✅ هذه المسودة منشورة بالفعل (الإصدار '+activeScene.live_revision+').'
          :'المسودة '+activeScene.draft_revision+
            ' محفوظة — المنشور '+activeScene.live_revision+'. راجع الحدود واضغط اعتماد ونشر.';
    E('village-publish-state').textContent=message;
  };
  const markSceneDirty=()=>{
    if(!sceneDirty){
      sceneDirty=true;
      E('village-publish-qa').checked=false;
      refreshVillagePublish();
    }
  };
  const limit=(x,min,max)=>Math.min(max,Math.max(min,Number.isFinite(x)?x:min));
  const selected=()=>placed.find(o=>o.id===selection);

  // A paired panorama occupies the complete preview surface; stage thumbnails
  // are the visual drag handles for mapping a puzzle to its actual building.
  let sceneMode='restoration_map',zones=[],selectedZone=null,chosenStage=null,zoneDrag=null;
  let panoramaRatio=4/3;
  const zoneById=()=>zones.find(z=>z.id===selectedZone);
  const sceneStage=id=>levels.find(l=>l.id===id);
  const masterForLevel=id=>{
    const level=sceneStage(id);
    const rev=revisions.find(r=>r.id===level?.active_revision_id)||
      revisions.find(r=>r.level_id===id);
    return rev?'/admin/visual-studio/master/'+encodeURIComponent(rev.id):'';
  };
  const statusText=zone=>{
    const index=zones.indexOf(zone);
    const mode=E('scene-preview-mode').value;
    const count=Number(E('scene-preview-progress').value)||0;
    if(mode==='all'||(mode==='restored'&&index<count))return 'تم الترميم ✨';
    if(mode==='completed')return 'مكتملة — تحتاج الترميم';
    return 'مطفية';
  };
  const percent=v=>(Math.round(limit(v,0,1)*10000)/100)+'%';
  const zonePolygon=polygon=>'polygon('+polygon.map(p=>percent(p[0])+' '+percent(p[1])).join(', ')+')';
  const normalizedEvent=e=>{
    const rect=E('village-canvas').getBoundingClientRect();
    return [limit((e.clientX-rect.left)/rect.width,0,1),
      limit((e.clientY-rect.top)/rect.height,0,1)];
  };
  const chooseStage=id=>{
    chosenStage=id;
    E('stage-gallery').querySelectorAll('[data-level-id]').forEach(node=>{
      const on=node.dataset.levelId===id;
      node.classList.toggle('is-selected',on);
      node.setAttribute('aria-pressed',String(on));
    });
    if(id)E('zone-selection-label').textContent='الصورة المختارة: '+name(sceneStage(id))+' — اضغط المبنى في الخريطة';
  };
  const sceneStages=()=>{
    const host=E('stage-gallery');host.replaceChildren();
    const worldId=E('scene-world').value;
    const list=levels.filter(l=>l.world_id===worldId).sort((a,b)=>a.position-b.position);
    if(!list.length){clear(host,'أضف مراحل للعالم أولًا كي تستطيع ربطها بالمباني.');return;}
    for(const l of list){
      const card=document.createElement('button');card.type='button';
      card.className='vs-stage-card';card.draggable=true;
      card.dataset.levelId=l.id;card.setAttribute('aria-pressed','false');
      const src=masterForLevel(l.id);
      if(src){const img=document.createElement('img');img.src=src;img.alt='صورة مرحلة '+name(l);img.loading='lazy';card.append(img);}
      else{const icon=document.createElement('span');icon.textContent='🧩';card.append(icon);}
      const title=document.createElement('strong');title.textContent=l.display_code+' · '+name(l);
      card.append(title);
      if(zones.some(z=>z.level_id===l.id)){
        const assigned=document.createElement('small');assigned.textContent='مرتبط بمبنى ✓';card.append(assigned);
      }
      card.addEventListener('click',()=>chooseStage(l.id));
      card.addEventListener('dragstart',event=>{
        chooseStage(l.id);
        event.dataTransfer.setData('text/plain',l.id);
        event.dataTransfer.effectAllowed='copy';
      });
      host.append(card);
    }
    if(chosenStage)chooseStage(chosenStage);
  };
  const canUsePanorama=()=>{
    const dark=media.find(a=>a.id===E('scene-locked').value);
    const bright=media.find(a=>a.id===E('scene-restored').value);
    const status=E('vs-dimension-status');
    if(!dark||!bright){status.textContent='اختَر صورتين مرفوعتين للقرية لعرض الترميم.';return false;}
    if(!dark.width||!dark.height||!bright.width||!bright.height){
      status.textContent='الصور تحتاج أبعادًا مسجلة؛ ارفع الصورتين إلى مكتبة الصور.';return false;
    }
    if(dark.width!==bright.width||dark.height!==bright.height){
      status.textContent='⚠️ الصورتان بأبعاد مختلفة؛ ارفع صورتين متطابقتين.';return false;
    }
    status.textContent='✓ الصورتان متطابقتان: '+dark.width+' × '+dark.height+' بكسل';
    panoramaRatio=dark.width/dark.height;
    E('village-canvas').style.aspectRatio=String(dark.width)+' / '+String(dark.height);
    return true;
  };
  const addZone=(stage,p)=>{
    if(!sceneStage(stage)||sceneStage(stage).world_id!==E('scene-world').value)return;
    const existing=zones.find(z=>z.level_id===stage);
    if(existing){selectedZone=existing.id;drawRestoration();return;}
    const width=.09,height=.10,x=p[0],y=p[1];
    const zone={
      id:'zone_'+Math.random().toString(36).slice(2,11),level_id:stage,
      label:name(sceneStage(stage)),min_stars:1,polygon:[
        [limit(x-width,0,1),limit(y-height,0,1)],
        [limit(x+width,0,1),limit(y-height,0,1)],
        [limit(x+width,0,1),limit(y+height,0,1)],
        [limit(x-width,0,1),limit(y+height,0,1)],
      ],
    };
    zones.push(zone);selectedZone=zone.id;
    markSceneDirty();
    const range=E('scene-preview-progress');
    range.max=String(zones.length);
    drawRestoration();
    sceneStages();
  };
  const drawRestoration=()=>{
    const dark=image(E('scene-locked').value);
    const bright=image(E('scene-restored').value);
    const valid=canUsePanorama();
    const canvas=E('village-canvas'),base=E('village-base-image');
    base.style.display=dark?'block':'none';
    if(dark&&base.getAttribute('src')!==dark)base.src=dark;
    if(!dark)base.removeAttribute('src');
    canvas.style.backgroundImage='none';
    E('village-canvas-empty').hidden=Boolean(dark);
    E('village-objects').replaceChildren();
    const brightRoot=E('village-bright-layers'),overlay=E('village-restoration-overlay');
    brightRoot.replaceChildren();overlay.replaceChildren();
    const mode=E('scene-preview-mode').value;
    const range=E('scene-preview-progress');
    range.max=String(zones.length);
    if(Number(range.value)>zones.length)range.value=String(zones.length);
    const count=Number(range.value)||0;
    E('scene-preview-count').textContent=count+' / '+zones.length;
    E('scene-grid-toggle').checked=E('scene-grid-toggle').checked;
    canvas.classList.toggle('has-guides',E('scene-grid-toggle').checked);
    const namespace='http://www.w3.org/2000/svg';
    for(const [index,zone] of zones.entries()){
      const isBright=mode==='all'||(mode==='restored'&&index<count);
      if(isBright&&valid&&bright){
        const layer=document.createElement('img');
        layer.alt='';layer.src=bright;layer.draggable=false;
        layer.className='vs-bright-region';layer.style.clipPath=zonePolygon(zone.polygon);
        brightRoot.append(layer);
      }
      const polygon=document.createElementNS(namespace,'polygon');
      polygon.setAttribute('points',zone.polygon.map(p=>(p[0]*1000)+','+(p[1]*1000)).join(' '));
      polygon.setAttribute('class','vs-zone-shape'+(selectedZone===zone.id?' is-selected':''));
      polygon.setAttribute('tabindex','0');polygon.setAttribute('role','button');
      polygon.setAttribute('aria-label',name(sceneStage(zone.level_id))+' — '+statusText(zone));
      polygon.addEventListener('pointerdown',e=>{
        if(e.button!==0)return;e.stopPropagation();e.preventDefault();
        selectedZone=zone.id;chooseStage(zone.level_id);
        zoneDrag={kind:'move',zoneId:zone.id,last:normalizedEvent(e),pointer:e.pointerId};
        canvas.setPointerCapture(e.pointerId);drawRestoration();
      });
      polygon.addEventListener('keydown',e=>{
        if(e.key==='Enter'||e.key===' '){e.preventDefault();selectedZone=zone.id;drawRestoration();}
      });
      overlay.append(polygon);
      const middle=zone.polygon.reduce((a,p)=>[a[0]+p[0]/zone.polygon.length,a[1]+p[1]/zone.polygon.length],[0,0]);
      const tag=document.createElement('div');tag.className='vs-stage-marker';
      tag.style.left=percent(middle[0]);tag.style.top=percent(middle[1]);
      const thumbnail=masterForLevel(zone.level_id);
      if(thumbnail){const img=document.createElement('img');img.src=thumbnail;img.alt='';tag.append(img);}
      const label=document.createElement('span');label.textContent=name(sceneStage(zone.level_id))+' · '+statusText(zone);tag.append(label);
      brightRoot.append(tag);
      if(zone.id===selectedZone){
        zone.polygon.forEach((p,pointIndex)=>{
          const circle=document.createElementNS(namespace,'circle');
          circle.setAttribute('cx',String(p[0]*1000));
          circle.setAttribute('cy',String(p[1]*1000));
          circle.setAttribute('r','10');circle.setAttribute('class','vs-zone-handle');
          circle.setAttribute('aria-label','حرّك نقطة حدود المبنى '+(pointIndex+1));
          circle.addEventListener('pointerdown',e=>{
            if(e.button!==0)return;e.preventDefault();e.stopPropagation();
            zoneDrag={kind:'vertex',zoneId:zone.id,vertex:pointIndex,pointer:e.pointerId};
            canvas.setPointerCapture(e.pointerId);
          });
          overlay.append(circle);
        });
      }
    }
    const current=zoneById();
    E('zone-selection-label').textContent=current
      ?name(sceneStage(current.level_id))+' · '+statusText(current)
      :(chosenStage?'اضغط على موضع '+name(sceneStage(chosenStage))+' لإضافته':'اسحب صورة مرحلة إلى المبنى المقابل في صورة القرية');
    E('zone-remove').disabled=!current;
    E('zone-add-vertex').disabled=!current;
  };
  const sceneModeUpdate=()=>{
    const restoration=sceneMode==='restoration_map';
    E('scene-mode').value=restoration?'restoration_map':'legacy';
    E('vs-panorama-fields').hidden=!restoration;
    E('vs-restoration-inspector').hidden=!restoration;
    E('vs-legacy-inspector').hidden=restoration;
    E('vs-restoration-toolbar').hidden=!restoration;
    E('village-restoration-overlay').hidden=!restoration;
    E('village-bright-layers').hidden=!restoration;
    E('village-base-image').hidden=!restoration;
    document.querySelectorAll('.vs-legacy-only').forEach(el=>el.hidden=restoration);
    E('stage-gallery').hidden=!restoration;
    for(const [id,mode] of [['mode-restoration','restoration_map'],['mode-legacy','legacy']]){
      const btn=E(id),active=sceneMode===mode;
      btn.classList.toggle('is-active',active);btn.setAttribute('aria-pressed',String(active));
    }
  };
  const setSceneMode=mode=>{
    if(sceneMode!==mode)markSceneDirty();
    sceneMode=mode;sceneModeUpdate();draw();sceneStages();
  };

  const sync=()=>{
    E('scene-objects').value=JSON.stringify(placed);
    E('scene-mode').value=sceneMode;
    E('scene-restoration').value=sceneMode==='restoration_map'?JSON.stringify({
      mode:'restoration_map',locked_asset_id:E('scene-locked').value||null,
      restored_asset_id:E('scene-restored').value||null,zones,
    }):'';
  };
  const showInspector=()=>{
    const o=selected();
    E('object-label').textContent=o?'العنصر '+o.id:'اختر عنصرًا من المشهد';
    for(const id of ['object-type','object-stage','object-scale','object-z','object-x','object-y'])
      E(id).disabled=!o;
    if(!o)return;
    E('object-type').value=o.building_id||'';
    E('object-stage').value=o.stage||0;
    E('object-scale').value=o.scale??1;
    E('object-z').value=o.z||0;
    E('object-x').value=(o.x*100).toFixed(1);
    E('object-y').value=(o.y*100).toFixed(1);
  };
  const draw=()=>{
    if(sceneMode==='restoration_map'){drawRestoration();sync();return;}
    E('village-canvas').style.aspectRatio='4 / 3';
    E('village-base-image').removeAttribute('src');
    E('village-canvas-empty').hidden=true;
    const bg=image(E('scene-bg').value);
    E('village-canvas').style.backgroundImage=bg?'url("'+bg+'")':'';
    const root=E('village-objects');root.replaceChildren();
    for(const o of [...placed].sort((a,b)=>Number(a.z||0)-Number(b.z||0))){
      const src=image(o.asset_id);if(!src)continue;
      const div=document.createElement('div');
      div.className='vs-object'+(o.id===selection?' is-selected':'');
      div.style.left=(limit(o.x,0,1)*100)+'%';div.style.top=(limit(o.y,0,1)*100)+'%';
      div.style.transform='translate(-50%,-50%) scale('+limit(Number(o.scale??1),.1,4)+')';
      div.style.zIndex=String(limit(Number(o.z??0),-100,100)+101);
      const img=document.createElement('img');img.src=src;img.alt='عنصر في القرية';
      const title=document.createElement('strong');title.textContent=o.building_id||o.asset_id.slice(0,8);
      div.append(img,title);
      div.addEventListener('pointerdown',ev=>{
        ev.preventDefault();selection=o.id;showInspector();
        div.classList.add('is-selected');div.setPointerCapture(ev.pointerId);
        const rect=E('village-canvas').getBoundingClientRect();
        const move=e=>{
          if(e.pointerId!==ev.pointerId)return;
          o.x=Math.round(limit((e.clientX-rect.left)/rect.width,0,1)*1000)/1000;
          o.y=Math.round(limit((e.clientY-rect.top)/rect.height,0,1)*1000)/1000;
          div.style.left=(o.x*100)+'%';div.style.top=(o.y*100)+'%';sync();showInspector();
          markSceneDirty();
        };
        div.addEventListener('pointermove',move);
        const end=()=>{div.removeEventListener('pointermove',move);draw();};
        div.addEventListener('pointerup',end,{once:true});
        div.addEventListener('pointercancel',end,{once:true});
      });root.append(div);
    }
    sync();showInspector();
  };
  const scenes=docs.filter(d=>d.kind==='village_scene');
  const sceneSelect=E('village-picker');
  const fillSceneSelect=()=>{
    sceneSelect.replaceChildren(option('','+ قرية جديدة'));
    for(const d of scenes)sceneSelect.append(option(d.id,name(d)+' · '+(d.world_id||'')));
  };
  const openScene=d=>{
    activeScene=d;
    placed=Array.isArray(d?.draft_payload?.objects)
      ?JSON.parse(JSON.stringify(d.draft_payload.objects)):[];
    selection=null;
    E('scene-id').value=d?.id||'';E('scene-revision').value=d?.draft_revision||1;
    E('scene-slug').value=d?.slug||'';E('scene-slug').readOnly=!!d;
    const requestedWorld=worlds.some(w=>w.id===deepLink.get('world'))
      ?deepLink.get('world'):worlds[0]?.id||'';
    E('scene-world').value=d?.world_id||requestedWorld;
    E('scene-ar').value=d?.title?.ar||'';E('scene-en').value=d?.title?.en||'';
    E('scene-position').value=d?.position||(scenes.length+1);
    E('scene-bg').value=d?.draft_payload?.background_asset_id||'';
    const restored=d?.draft_payload?.mode==='restoration_map';
    sceneMode=restored||!d?'restoration_map':'legacy';
    zones=restored&&Array.isArray(d.draft_payload.zones)
      ?JSON.parse(JSON.stringify(d.draft_payload.zones)):[];
    selectedZone=null;chosenStage=null;
    E('scene-locked').value=d?.draft_payload?.locked_asset_id||'';
    E('scene-restored').value=d?.draft_payload?.restored_asset_id||'';
    imagePickers.get('scene-locked')?.refresh();
    imagePickers.get('scene-restored')?.refresh();
    E('scene-preview-mode').value='restored';
    E('scene-preview-progress').value='0';
    sceneModeUpdate();
    sceneStages();
    sceneSelect.value=d?.id||'';
    sceneDirty=false;
    E('village-publish-qa').checked=false;
    refreshVillagePublish();
    draw();
  };
  const addObject=id=>{
    if(!media.some(x=>x.id===id))return;
    if(!E('scene-slug').value)E('scene-slug').value='village_'+String(Date.now()).slice(-10);
    if(!E('scene-ar').value)E('scene-ar').value='قرية جديدة';
    if(!E('scene-en').value)E('scene-en').value='New Village';
    const o={id:'obj_'+Math.random().toString(36).slice(2,11),asset_id:id,
      x:.5,y:.5,scale:1,z:0,building_id:null,stage:0};
    placed.push(o);selection=o.id;markSceneDirty();draw();tab('villages');
  };
  sceneSelect.addEventListener('change',()=>openScene(scenes.find(d=>d.id===sceneSelect.value)||null));
  E('new-village').addEventListener('click',()=>{openScene(null);E('scene-slug').focus();});
  // Direct uploads use the SAME server-side image decoder/8MB limit as the
  // central library; the new ID is inserted into both selectors immediately.
  for(const role of ['locked','restored']){
    const input=E('scene-'+role+'-upload');
    const button=E('scene-'+role+'-upload-btn');
    button.addEventListener('click',async()=>{
      const file=input.files?.[0];
      if(!file){E('vs-dimension-status').textContent='اختر صورة PNG أو JPEG أو WebP أولًا.';input.focus();return;}
      if(file.size>8*1024*1024){
        E('vs-dimension-status').textContent='الصورة أكبر من 8MB. اختر نسخة أصغر.';return;
      }
      button.disabled=true;
      E('vs-dimension-status').textContent='جاري رفع صورة القرية والتحقق منها...';
      try{
        const form=new FormData();
        form.append('_token',document.querySelector('meta[name="csrf-token"]').content);
        form.append('action','media_upload');
        form.append('image',file);
        const response=await fetch('/admin/visual-studio',{
          method:'POST',body:form,credentials:'same-origin',
          headers:{'Accept':'application/json'},
        });
        if(!response.ok){
          const error=await response.json().catch(()=>({}));
          const detail=Object.values(error.errors||{}).flat().join(' · ');
          throw new Error(detail||error.message||('HTTP '+response.status));
        }
        const item=await response.json();
        if(!item.id||!item.width||!item.height)throw new Error('تعذر استلام معرف الصورة المرفوعة.');
        media.unshift(item);
        imageOptions.unshift({
          value:item.id,label:(item.label_ar||file.name)+' · '+item.mime.replace('image/',''),
        });
        for(const id of ['scene-locked','scene-restored'])
          selectOptions(id,imageOptions,'اختر صورة القرية');
        E('scene-'+role).value=item.id;
        E('scene-'+role).dispatchEvent(new Event('change',{bubbles:true}));
        imagePickers.get('scene-'+role)?.refresh();
        assetGrid();
        input.value='';
        E('vs-dimension-status').textContent='✓ تم رفع الصورة واختيارها ('+
          item.width+' × '+item.height+').';
      }catch(error){
        E('vs-dimension-status').textContent='تعذر رفع الصورة: '+error.message;
      }finally{button.disabled=false;}
    });
  }
  E('scene-bg').addEventListener('change',draw);
  E('scene-locked').addEventListener('change',draw);
  E('scene-restored').addEventListener('change',draw);
  E('scene-world').addEventListener('change',()=>{zones=[];selectedZone=null;chosenStage=null;sceneStages();draw();});
  E('mode-restoration').addEventListener('click',()=>setSceneMode('restoration_map'));
  E('mode-legacy').addEventListener('click',()=>setSceneMode('legacy'));
  for(const id of ['scene-preview-mode','scene-preview-progress','scene-grid-toggle'])
    E(id).addEventListener('input',draw);
  const canvas=E('village-canvas');
  canvas.addEventListener('dragover',e=>{if(sceneMode==='restoration_map'){e.preventDefault();e.dataTransfer.dropEffect='copy';}});
  canvas.addEventListener('drop',e=>{
    if(sceneMode!=='restoration_map')return;
    e.preventDefault();
    const stage=e.dataTransfer.getData('text/plain');
    if(stage&&canUsePanorama()){chooseStage(stage);addZone(stage,normalizedEvent(e));}
  });
  canvas.addEventListener('pointerdown',e=>{
    if(sceneMode!=='restoration_map'||zoneDrag||e.button!==0||!chosenStage||!canUsePanorama())return;
    if(e.target.closest('.vs-zone-shape')||e.target.closest('.vs-zone-handle'))return;
    addZone(chosenStage,normalizedEvent(e));
  });
  canvas.addEventListener('pointermove',e=>{
    if(!zoneDrag||zoneDrag.pointer!==e.pointerId)return;
    const zone=zones.find(z=>z.id===zoneDrag.zoneId);
    if(!zone)return;
    const p=normalizedEvent(e);
    zoneDrag.moved=true;
    if(zoneDrag.kind==='vertex')zone.polygon[zoneDrag.vertex]=[p[0],p[1]];
    else{
      const x=p[0]-zoneDrag.last[0],y=p[1]-zoneDrag.last[1];
      const minX=Math.min(...zone.polygon.map(q=>q[0]));
      const maxX=Math.max(...zone.polygon.map(q=>q[0]));
      const minY=Math.min(...zone.polygon.map(q=>q[1]));
      const maxY=Math.max(...zone.polygon.map(q=>q[1]));
      const dx=limit(x,-minX,1-maxX),dy=limit(y,-minY,1-maxY);
      zone.polygon=zone.polygon.map(q=>[q[0]+dx,q[1]+dy]);
      zoneDrag.last=p;
    }
    drawRestoration();sync();
  });
  const finishZoneDrag=()=>{
    if(zoneDrag){
      if(zoneDrag.moved)markSceneDirty();
      zoneDrag=null;drawRestoration();sync();
    }
  };
  canvas.addEventListener('pointerup',finishZoneDrag);
  canvas.addEventListener('pointercancel',finishZoneDrag);
  E('zone-remove').addEventListener('click',()=>{
    if(!selectedZone)return;
    zones=zones.filter(z=>z.id!==selectedZone);selectedZone=null;
    markSceneDirty();
    sceneStages();drawRestoration();sync();
  });
  E('zone-add-vertex').addEventListener('click',()=>{
    const z=zoneById();if(!z||z.polygon.length>=40)return;
    let best=0,longest=-1;
    z.polygon.forEach((p,i)=>{
      const q=z.polygon[(i+1)%z.polygon.length];
      const size=(p[0]-q[0])**2+(p[1]-q[1])**2;
      if(size>longest){longest=size;best=i;}
    });
    const a=z.polygon[best],b=z.polygon[(best+1)%z.polygon.length];
    z.polygon.splice(best+1,0,[(a[0]+b[0])/2,(a[1]+b[1])/2]);
    markSceneDirty();
    drawRestoration();sync();
  });
  E('village-form').addEventListener('input',markSceneDirty);
  E('village-form').addEventListener('change',markSceneDirty);
  E('village-publish-form').addEventListener('submit',e=>{
    if(!activeScene?.id||sceneDirty||
       E('village-publish-id').value!==activeScene.id||
       E('village-publish-revision').value!==String(activeScene.draft_revision)){
      e.preventDefault();
      E('village-publish-state').textContent='احفظ المسودة أولًا ثم أعد مراجعة واعتماد الإصدار المحفوظ.';
    }
  });
  E('village-form').addEventListener('submit',e=>{
    if(sceneMode==='restoration_map'&&!canUsePanorama()){
      e.preventDefault();E('vs-dimension-status').focus();return;
    }
    sync();
  });
  for(const id of ['object-type','object-stage','object-scale','object-z','object-x','object-y']){
    E(id).addEventListener('input',()=>{
      const o=selected();if(!o)return;
      o.building_id=E('object-type').value||null;
      o.stage=limit(Number(E('object-stage').value),0,4);
      o.scale=limit(Number(E('object-scale').value),.1,4);
      o.z=limit(Number(E('object-z').value),-100,100);
      o.x=limit(Number(E('object-x').value)/100,0,1);
      o.y=limit(Number(E('object-y').value)/100,0,1);
      markSceneDirty();draw();
    });
  }
  E('remove-object').addEventListener('click',()=>{
    if(!selected())return;
    placed=placed.filter(o=>o.id!==selection);selection=null;markSceneDirty();draw();
  });
  fillSceneSelect();
  openScene(scenes.find(d=>d.id===deepLink.get('village'))||
    scenes.find(d=>d.world_id===deepLink.get('world'))||scenes[0]||null);
})();