/* PuzzleQuest browser studio. UI controls manipulate draft data only. */
(() => {
  'use strict';
  const E=id=>document.getElementById(id);
  const data=JSON.parse(E('vs-data').content.textContent);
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
  for(const id of ['scene-world','level-world','level-world-filter'])
    selectOptions(id,worldOptions,id==='level-world-filter'?'كل العوالم':null);
  for(const id of ['scene-bg','art-cover','art-background'])
    selectOptions(id,imageOptions,'بدون صورة');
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
  let chosenWorld=null,chosenLevel=null;
  const paintArt=()=>{
    for(const [field,picture] of [['art-cover','world-cover-preview'],['art-background','world-bg-preview']]){
      const src=image(E(field).value);
      if(src)E(picture).src=src;else E(picture).removeAttribute('src');
      E(picture).style.opacity=src?'1':'.35';
    }
  };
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
    const art=docs.find(d=>d.kind==='world_art'&&d.world_id===w.id);
    E('art-doc-id').value=art?.id||'';E('art-revision').value=art?.draft_revision||1;
    E('art-slug').value=art?.slug||('world_'+w.id).slice(0,80);
    E('art-world').value=w.id;E('art-ar').value=w.title?.ar||w.id;
    E('art-en').value=w.title?.en||w.id;E('art-position').value=art?.position||w.position;
    E('art-cover').value=art?.draft_payload?.cover_asset_id||'';
    E('art-background').value=art?.draft_payload?.background_asset_id||'';
    E('world-art-hint').textContent=art?'مسودة '+art.draft_revision+' / منشور '+art.live_revision:'ابدأ بإضافة صور للعالم';
    E('world-art-form').querySelector('button[type="submit"],button:not([type])').disabled=false;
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
    paintArt();worldsList();E('world-id').focus();
  });
  E('art-cover').addEventListener('change',paintArt);
  E('art-background').addEventListener('change',paintArt);
  if(worlds.length)openWorld(worlds[0]);else worldsList();

  const relevantLevels=()=>levels.filter(l=>!E('level-world-filter').value||l.world_id===E('level-world-filter').value);
  const levelsList=()=>{
    clear(E('level-list'),relevantLevels().length?'':'لا توجد مراحل هنا');
    for(const l of relevantLevels())E('level-list').append(listButton(l.display_code+' · '+name(l),
      l.published?'منشور':'مسودة',()=>openLevel(l),chosenLevel?.id===l.id));
  };
  const levelPredecessors=()=>{
    const old=E('level-previous').value;
    selectOptions('level-previous',levels.filter(l=>l.world_id===E('level-world').value&&l.id!==E('level-id').value)
      .map(l=>({value:l.id,label:l.display_code+' · '+name(l)})),'بدون / المرحلة الأولى');
    E('level-previous').value=old;
  };
  let pieceRequest=0;
  const showRevision=async revision=>{
    const serial=++pieceRequest;
    E('level-master').src='/admin/visual-studio/master/'+encodeURIComponent(revision.id);
    E('level-image-caption').textContent=(revision.state==='published'?'منشور':'مسودة')+' · '+revision.level_id;
    clear(E('level-pieces'),'جاري جلب توزيع صور القطع...');
    E('level-piece-summary').textContent='معاينة الإصدار '+revision.revision;
    try{
      const response=await fetch('/admin/visual-studio/revision-assets/'+encodeURIComponent(revision.id),
        {credentials:'same-origin',headers:{'Accept':'application/json'}});
      if(!response.ok)throw new Error('HTTP '+response.status);
      const data=await response.json();
      if(serial!==pieceRequest)return;
      clear(E('level-pieces'),data.pieces.length?'':'لا توجد صور قطع متاحة لهذا الإصدار.');
      E('level-piece-summary').textContent='المرحلة '+data.level_id+' · '+data.piece_count+
        ' قطعة · '+data.state+' (المعاينة للإدارة فقط)';
      for(const piece of data.pieces){
        const card=document.createElement('figure');
        const image=document.createElement('img');
        image.loading='lazy';image.alt='قطعة '+piece.id;
        image.src='/admin/visual-studio/piece/'+encodeURIComponent(revision.id)+'/'+piece.path;
        const label=document.createElement('figcaption');label.textContent=piece.id;
        card.append(image,label);E('level-pieces').append(card);
      }
    }catch(error){
      if(serial===pieceRequest){
        clear(E('level-pieces'),'تعذر تحميل صور قطع الإصدار: '+error.message);
      }
    }
  };
  const openLevel=l=>{
    chosenLevel=l;E('level-id').value=l.id;E('level-id').readOnly=true;
    E('level-world').value=l.world_id;E('level-code').value=l.display_code;E('level-code').readOnly=true;
    E('level-ar').value=l.title?.ar||'';E('level-en').value=l.title?.en||'';
    E('level-position').value=l.position;
    E('unpublish-level-id').value=l.id;
    E('level-hide-form').querySelector('button').disabled=!l.published;
    levelPredecessors();
    E('level-previous').value=l.previous_level_id||'';
    const list=revisions.filter(r=>r.level_id===l.id);
    clear(E('level-revisions'),list.length?'':'لا توجد أصول صور للمرحلة');
    for(const rev of list)E('level-revisions').append(listButton(rev.state,
      rev.revision.slice(0,25),()=>showRevision(rev),rev.id===l.active_revision_id));
    if(list.length)showRevision(list.find(r=>r.id===l.active_revision_id)||list[0]);
    else E('level-master').removeAttribute('src');
    levelsList();
  };
  E('level-world-filter').addEventListener('change',levelsList);
  E('level-world').addEventListener('change',levelPredecessors);
  E('new-level').addEventListener('click',()=>{
    chosenLevel=null;E('level-form').reset();E('level-id').readOnly=false;E('level-code').readOnly=false;
    E('level-world').value=E('level-world-filter').value||worlds[0]?.id||'';
    const position=levels.filter(l=>l.world_id===E('level-world').value).length+1;
    const w=worlds.find(w=>w.id===E('level-world').value);
    E('level-position').value=position;E('level-code').value=(w?.position||1)+'-'+position;
    E('unpublish-level-id').value='';
    E('level-hide-form').querySelector('button').disabled=true;
    levelPredecessors();levelsList();E('level-id').focus();
  });
  if(levels.length)openLevel(levels[0]);else levelsList();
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
  if(comparable.length){compare.value=comparable[0].id;showCompare();}
  let activeScene=null,placed=[],selection=null;
  const limit=(x,min,max)=>Math.min(max,Math.max(min,Number.isFinite(x)?x:min));
  const selected=()=>placed.find(o=>o.id===selection);
  const sync=()=>{E('scene-objects').value=JSON.stringify(placed);};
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
    E('scene-world').value=d?.world_id||worlds[0]?.id||'';
    E('scene-ar').value=d?.title?.ar||'';E('scene-en').value=d?.title?.en||'';
    E('scene-position').value=d?.position||(scenes.length+1);
    E('scene-bg').value=d?.draft_payload?.background_asset_id||'';
    sceneSelect.value=d?.id||'';draw();
  };
  const addObject=id=>{
    if(!media.some(x=>x.id===id))return;
    if(!E('scene-slug').value)E('scene-slug').value='village_'+String(Date.now()).slice(-10);
    if(!E('scene-ar').value)E('scene-ar').value='قرية جديدة';
    if(!E('scene-en').value)E('scene-en').value='New Village';
    const o={id:'obj_'+Math.random().toString(36).slice(2,11),asset_id:id,
      x:.5,y:.5,scale:1,z:0,building_id:null,stage:0};
    placed.push(o);selection=o.id;draw();tab('villages');
  };
  sceneSelect.addEventListener('change',()=>openScene(scenes.find(d=>d.id===sceneSelect.value)||null));
  E('new-village').addEventListener('click',()=>{openScene(null);E('scene-slug').focus();});
  E('scene-bg').addEventListener('change',draw);
  E('village-form').addEventListener('submit',sync);
  for(const id of ['object-type','object-stage','object-scale','object-z','object-x','object-y']){
    E(id).addEventListener('input',()=>{
      const o=selected();if(!o)return;
      o.building_id=E('object-type').value||null;
      o.stage=limit(Number(E('object-stage').value),0,4);
      o.scale=limit(Number(E('object-scale').value),.1,4);
      o.z=limit(Number(E('object-z').value),-100,100);
      o.x=limit(Number(E('object-x').value)/100,0,1);
      o.y=limit(Number(E('object-y').value)/100,0,1);
      draw();
    });
  }
  E('remove-object').addEventListener('click',()=>{
    if(!selected())return;
    placed=placed.filter(o=>o.id!==selection);selection=null;draw();
  });
  fillSceneSelect();openScene(scenes[0]||null);
})();