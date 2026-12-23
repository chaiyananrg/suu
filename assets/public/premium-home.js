(() => {
 const root=document.querySelector('[data-announcement-home]');if(root){
 let items=[],index=0;const en=root.dataset.lang==='en';
 const content=root.querySelector('[data-notice-content]'),nav=root.querySelector('.notice-nav'),count=root.querySelector('[data-notice-count]'),dialog=root.querySelector('[data-notice-dialog]'),detail=root.querySelector('[data-notice-detail]'),title=root.querySelector('#notice-dialog-title'),prev=root.querySelector('[data-notice-prev]'),next=root.querySelector('[data-notice-next]');
 const el=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
 const imgPath=(row)=>typeof row.image==='string'&&/^\/announcement-image(?:\.php)?\?id=\d+$/.test(row.image)?row.image:null;
 const show=(row)=>{title.textContent=row.title;detail.replaceChildren();const src=imgPath(row);if(src){const img=el('img');img.src=src;img.alt=row.title;detail.append(img);}if(row.body)detail.append(el('p','',row.body));if(typeof dialog.showModal==='function')dialog.showModal();else dialog.setAttribute('open','');};
 const render=()=>{content.replaceChildren();nav.hidden=items.length<2;if(!items.length){content.append(el('p','notice-empty',en?'No announcements yet.':'ยังไม่มีประกาศใหม่'));return;}
 const row=items[index];const card=el('article','notice-tile');const src=imgPath(row);if(src){const thumb=el('button','notice-thumb');thumb.type='button';thumb.setAttribute('aria-label',en?'Open announcement image':'เปิดภาพประกาศ');const img=el('img');img.src=src;img.alt=row.title;img.addEventListener('error',()=>{thumb.remove()});thumb.append(img);thumb.onclick=()=>show(row);card.append(thumb);}
 const text=el('div','notice-text');text.append(el('h3','',row.title));if(row.body)text.append(el('p','',row.body));else if(row.created_at)text.append(el('p','',String(row.created_at).slice(0,10)));card.append(text);const open=el('button','notice-open',en?'Read more →':'ดูประกาศ →');open.type='button';open.onclick=()=>show(row);card.append(open);content.append(card);count.textContent=(index+1)+' / '+items.length;prev.disabled=index===0;next.disabled=index===items.length-1;};
 prev.onclick=()=>{if(index>0){index--;render();}};next.onclick=()=>{if(index<items.length-1){index++;render();}};
 root.querySelector('[data-notice-close]').onclick=()=>{if(dialog.close)dialog.close();else dialog.removeAttribute('open');};dialog.addEventListener('click',e=>{if(e.target===dialog&&dialog.close)dialog.close()});
 async function load(){
 content.replaceChildren(el('div','notice-loading',en?'Loading announcements…':'กำลังโหลดประกาศ…'));nav.hidden=true;
 for(const path of ['/announcements-feed','/announcements-feed.php']){
  try{const response=await fetch(path,{credentials:'same-origin',cache:'no-store'});if(!response.ok)continue;const rows=await response.json();if(!Array.isArray(rows))continue;items=rows.filter(r=>r&&typeof r.title==='string').slice(0,6);index=0;render();return;}catch(_){}
 }
 content.replaceChildren(el('span','notice-empty',en?'Announcements unavailable. ':'โหลดประกาศไม่สำเร็จ '));const retry=el('button','notice-retry',en?'Retry':'ลองใหม่');retry.type='button';retry.onclick=load;content.append(retry);
 }
 load();
 }
 const home=document.querySelector('[data-premium-home]');if(!home)return;
 const motion=matchMedia('(prefers-reduced-motion: reduce)'),stage=home.querySelector('[data-showcase]'),tabs=Array.from(home.querySelectorAll('[data-scene-tab]')),toggle=home.querySelector('[data-motion-toggle]'),en=home.dataset.lang==='en';
 if(!stage||!toggle||!tabs.length)return;
 let scene=0,paused=motion.matches,visible=true,timer=null,raf=0,x=0,y=0;
 const stop=()=>{clearInterval(timer);timer=null};
 function start(){stop();if(!paused&&visible&&!document.hidden)timer=setInterval(()=>select((scene+1)%tabs.length),6500)}
 function select(i){scene=i;stage.dataset.scene=tabs[i].dataset.sceneTab;tabs.forEach((b,j)=>{b.classList.toggle('active',j===i);b.setAttribute('aria-pressed',String(j===i))})}
 function pause(flag){paused=flag;stage.dataset.paused=String(flag);home.dataset.motionPaused=String(flag);toggle.setAttribute('aria-label',flag?(en?'Play animation':'เล่นภาพเคลื่อนไหว'):(en?'Pause animation':'หยุดภาพเคลื่อนไหว'));toggle.title=toggle.getAttribute('aria-label');if(flag){x=y=0;paint()}start()}
 function paint(){if(raf)return;raf=requestAnimationFrame(()=>{raf=0;stage.style.setProperty('--mx',x.toFixed(3));stage.style.setProperty('--my',y.toFixed(3));const r=stage.getBoundingClientRect();stage.style.setProperty('--scroll',paused?'0':Math.max(-1,Math.min(1,(innerHeight/2-(r.top+r.height/2))/innerHeight)).toFixed(3))})}
 tabs.forEach((b,i)=>b.onclick=()=>{select(i);start()});toggle.onclick=()=>pause(!paused);pause(paused);
 if('IntersectionObserver' in window){const io=new IntersectionObserver(entries=>{visible=entries[0].isIntersecting;stage.dataset.offscreen=String(!visible);if(!visible){x=y=0;paint()}start()},{threshold:.1});io.observe(stage)}
 const onPointer=e=>{if(paused||e.pointerType==='touch'||!visible)return;const r=stage.getBoundingClientRect();x=Math.max(-1,Math.min(1,(e.clientX-r.left-r.width/2)/(r.width/2)));y=Math.max(-1,Math.min(1,(e.clientY-r.top-r.height/2)/(r.height/2)));paint()};
 stage.addEventListener('pointermove',onPointer,{passive:true});stage.addEventListener('pointerleave',()=>{x=y=0;paint()},{passive:true});window.addEventListener('scroll',()=>{if(visible&&!paused)paint()},{passive:true});document.addEventListener('visibilitychange',start);motion.addEventListener?.('change',e=>pause(e.matches));
 if(!motion.matches&&'IntersectionObserver' in window){home.classList.add('motion-ready');const obs=new IntersectionObserver(entries=>{for(const e of entries)if(e.isIntersecting){e.target.classList.remove('pending-reveal');e.target.classList.add('revealed');obs.unobserve(e.target)}},{threshold:.1});home.querySelectorAll('[data-reveal]').forEach(n=>{if(n.getBoundingClientRect().top>innerHeight+20)n.classList.add('pending-reveal');obs.observe(n)})}
})();
