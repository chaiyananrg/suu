(() => {
 let running=false;
 async function check(){
   if(running||document.visibilityState==='hidden')return;
   running=true;
   try{
     const r=await fetch('/user/session',{credentials:'same-origin',cache:'no-store'});
     if(r.status===401){
       if(window.parent!==window && window.parent.location.origin===location.origin)window.parent.location.replace('/user/login');
       else location.replace('/user/login');
     }
   }catch(_){}finally{running=false;}
 }
 setInterval(check,30000);
 document.addEventListener('visibilitychange',check);
 window.addEventListener('pageshow',check);
})();
