(async()=> {
 const sections=document.querySelectorAll('[data-suu-announcements]');
 if(!sections.length)return;
 try{
 const response=await fetch('/announcements-feed',{credentials:'omit',cache:'no-store'});
 if(!response.ok)return;
 const rows=await response.json();if(!Array.isArray(rows)||!rows.length)return;
 const node=(tag,cls,text)=>{const el=document.createElement(tag);if(cls)el.className=cls;if(text!==undefined)el.textContent=text;return el;};
 for(const section of sections){
  const grid=node('div','announcement-grid');
  for(const r of rows){
   const card=node('article','announcement-card');
   if(typeof r.image==='string' && /^\/announcement-image\?id=\d+$/.test(r.image)){
    const img=node('img');img.src=r.image;img.alt=r.title;img.loading='lazy';card.append(img);
   }
   const content=node('div');content.append(node('small','',String(r.created_at||'').slice(0,10)),node('h3','',r.title),node('p','',r.body));card.append(content);grid.append(card);
  }
  section.append(grid);section.hidden=false;
 }
 }catch(e){/* public content remains accessible when database is down */}
})();
