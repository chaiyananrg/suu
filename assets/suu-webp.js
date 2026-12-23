(() => {
  async function convert(file, edge=2400) {
    if (!file || !['image/jpeg','image/png','image/webp'].includes(file.type) || file.size>12582912) throw Error('JPEG, PNG or WebP ≤ 12 MB');
    const url=URL.createObjectURL(file), img=new Image();
    try {
      img.src=url; await img.decode();
      if (img.naturalWidth*img.naturalHeight>40000000) throw Error('Image exceeds 40 megapixels');
      let scale=Math.min(1,edge/Math.max(img.naturalWidth,img.naturalHeight));
      if(file.type==='image/webp' && file.size<=2097152 && scale===1) return file;
      const c=document.createElement('canvas'),ctx=c.getContext('2d');
      for(let i=0;i<3;i++){
        c.width=Math.max(1,Math.round(img.naturalWidth*scale));c.height=Math.max(1,Math.round(img.naturalHeight*scale));
        ctx.drawImage(img,0,0,c.width,c.height);
        for(const q of [.88,.82,.76]){
          const b=await new Promise(r=>c.toBlob(r,'image/webp',q));
          if(!b||b.type!=='image/webp')throw Error('WebP encoding unavailable');
          if(b.size<=2097152)return new File([b],file.name.replace(/\.[^.]+$/,'')+'.webp',{type:'image/webp'});
        }
        scale*=.84;
      }
      throw Error('Cannot compress image to 2 MB');
    }finally{URL.revokeObjectURL(url);}
  }
  window.suuWebp=convert;
})();
