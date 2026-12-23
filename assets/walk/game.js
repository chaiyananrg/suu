'use strict';
const $=id=>document.getElementById(id),canvas=$('c'),coarse=matchMedia('(pointer:coarse)').matches
const clamp=(x,a,b)=>Math.max(a,Math.min(b,x)),amount=id=>+$(id).value/100
const sun=$('sun'),warm=$('warm'),portrait=()=>getComputedStyle($('rotate')).display!=='none'
let gl,state='boot',chosen=CHARS[0],avatar,page=0,epoch=0,started=false
const cast={},keys=new Set(),joy={on:false},view={yaw:0,pitch:.19,dist:5.4}
const P={x:0,z:25,y:-.92,vy:0,jump:0,face:Math.PI,near:null,busy:false,clip:0,t:0}
let jumpReq=false,ride=null,lift=0
let closeCamera=false, upload
function decode(buffer){
 const length=new DataView(buffer).getUint32(12,true)
 const model=JSON.parse(new TextDecoder().decode(new Uint8Array(buffer,20,length)))
 function array(id){
  const a=model.accessors[id],view=model.bufferViews[a.bufferView]
  const Type={5126:Float32Array,5123:Uint16Array,5121:Uint8Array}[a.componentType]
  return new Type(buffer,28+length+view.byteOffset,view.byteLength/Type.BYTES_PER_ELEMENT)
 }
 const mesh=model.meshes[0].primitives[0],a=mesh.attributes
 const clips=model.animations.map(clip=>{
  const time=array(clip.samplers[0].input)
  return {duration:time[time.length-1],tracks:clip.channels.map(c=>({id:c.target.node,values:array(clip.samplers[c.sampler].output)}))}
 })
 const bones=model.nodes.slice(0,-1)
 bones.forEach((b,i)=>{
  for(const child of b.children||[])bones[child].parent=i
  b.bind=b.translation.map((x,j)=>x+(i?bones[b.parent].bind[j]:0))
 })
 return {bones,clips,pos:array(a.POSITION),normal:array(a.NORMAL),indices:array(mesh.indices),joints:array(a.JOINTS_0),color:array(a.COLOR_0)}
}
function multiply(a,b){
 const [x,y,z,w]=a,[u,v,s,t]=b
 return [w*u+x*t+y*s-z*v,w*v-x*s+y*t+z*u,w*s+x*v-y*u+z*t,w*t-x*u-y*v-z*s]
}
function rotate(q,p){
 return multiply(multiply(q,[...p,0]),[-q[0],-q[1],-q[2],q[3]]).slice(0,3)
}
function pose(model,clip,t){
 const bones=model.bones
 const frame=Math.min(23,Math.floor(t*24)),mix=t*24-frame
 const local=bones.map(()=>[0,0,0,1])
 for(const {id,values} of model.clips[clip].tracks){
  const size=id===0?3:4
  const q=Array.from({length:size},(_,i)=>values[frame*size+i]*(1-mix)+values[(frame+1)*size+i]*mix)
  local[id]=id?q.map(v=>v/Math.hypot(...q)):q
 }
 const state=[]
 for(let i=0;i<bones.length;i++){
  const b=bones[i],parent=state[b.parent]
  const center=i?rotate(parent.q,b.translation).map((v,j)=>v+parent.center[j]):local[0]
  state.push({center,q:i?multiply(parent.q,local[i]):[0,0,0,1]})
 }
 return state
}
function raster(model,size,clip,time,angle,tilt,zoom,light){
 const {bones,pos,normal,indices,joints,color}=model
 const state=pose(model,clip,time)
 const camera=multiply([Math.sin(tilt/2),0,0,Math.cos(tilt/2)],[0,Math.sin(angle/2),0,Math.cos(angle/2)])
 const transforms=state.map(({center,q},i)=>{
  const orientation=multiply(camera,q)
  const axes=[[1,0,0],[0,1,0],[0,0,1]].flatMap(axis=>rotate(orientation,axis))
  const pivot=rotate(camera,[center[0],center[1]-1.015,center[2]])
  return [...axes,...pivot,...bones[i].bind]
 })
 const pixels=new Uint8ClampedArray(size*size*4),depth=new Float32Array(size*size)
 depth.fill(-100)
 const projected=new Float32Array(pos.length/3*4)
 const scale=size*.341*zoom
 for(let i=0,j=0;i<pos.length;i+=3,j+=4){
  const m=transforms[joints[j]]
  const x=pos[i]-m[12],y=pos[i+1]-m[13],z=pos[i+2]-m[14]
  projected[j]=size*.5+scale*(m[9]+m[0]*x+m[3]*y+m[6]*z)
  projected[j+1]=size*.47-scale*(m[10]+m[1]*x+m[4]*y+m[7]*z)
  projected[j+2]=m[11]+m[2]*x+m[5]*y+m[8]*z
  const nx=normal[i],ny=normal[i+1],nz=normal[i+2]
  const u=m[0]*nx+m[3]*ny+m[6]*nz,v=m[1]*nx+m[4]*ny+m[7]*nz,w=m[2]*nx+m[5]*ny+m[8]*nz
  projected[j+3]=(.63+.39*Math.max(0,-.45*u+.65*v+.62*w)+.095*v+.16*Math.pow(1-Math.abs(w),3))*light
 }
 const p=projected
 for(let h=0;h<indices.length;h+=3){
  const a=indices[h]*4,b=indices[h+1]*4,c=indices[h+2]*4
  const ax=p[a],ay=p[a+1],bx=p[b],by=p[b+1],cx=p[c],cy=p[c+1]
  const area=(by-cy)*(ax-cx)+(cx-bx)*(ay-cy)
  if(area>=-.00001)continue
  const left=Math.max(0,Math.ceil(Math.min(ax,bx,cx))),right=Math.min(size-1,Math.floor(Math.max(ax,bx,cx)))
  const top=Math.max(0,Math.ceil(Math.min(ay,by,cy))),bottom=Math.min(size-1,Math.floor(Math.max(ay,by,cy)))
  if(left>right||top>bottom)continue
  const red=255*Math.pow(color[a]/255,.455),green=255*Math.pow(color[a+1]/255,.455),blue=255*Math.pow(color[a+2]/255,.455)
  for(let y=top;y<=bottom;y++){
   for(let x=left;x<=right;x++){
    const u=((by-cy)*(x-cx)+(cx-bx)*(y-cy))/area
    const v=((cy-ay)*(x-cx)+(ax-cx)*(y-cy))/area
    const w=1-u-v
    if(Math.min(u,v,w)<-.00001)continue
    const idx=y*size+x
    const z=u*p[a+2]+v*p[b+2]+w*p[c+2]
    if(z<=depth[idx])continue
    depth[idx]=z
    const l=u*p[a+3]+v*p[b+3]+w*p[c+3]
    pixels[idx*4]=red*l;pixels[idx*4+1]=green*l;pixels[idx*4+2]=blue*l;pixels[idx*4+3]=255
   }
  }
 }
 return pixels
}

function buildPark(){
 let seed=8172
 function random(){
  seed=(Math.imul(seed,1664525)+1013904223)>>>0
  return seed/4294967296
 }
 const groups=new Map()
 function triangle(color,a,b,c){
  if(!groups.has(color))groups.set(color,{pos:[],normal:[]})
  const group=groups.get(color)
  const u=b.map((x,i)=>x-a[i]),v=c.map((x,i)=>x-a[i])
  const normal=[u[1]*v[2]-u[2]*v[1],u[2]*v[0]-u[0]*v[2],u[0]*v[1]-u[1]*v[0]]
  const length=Math.hypot(...normal)
  if(length<1e-7)return
  const unit=normal.map(x=>x/length)
  group.pos.push(...a,...b,...c)
  group.normal.push(...unit,...unit,...unit)
 }
 function quad(color,a,b,c,d){
  triangle(color,a,b,c)
  triangle(color,a,c,d)
 }
 const tau=Math.PI*2
 const grade=-.953
 const grass='819957'
 const leaves=['315736','426839','507941','65894a','899c50']
 const pick=list=>list[Math.floor(random()*list.length)]
 function polar(angle,r,y){return [r*Math.sin(angle),y,r*Math.cos(angle)]}
 function terrain(r,a){
  if(r<=55)return grade
  const rise=Math.min(1,(r-55)/96)
  return grade+rise*(19+6*Math.sin(4*a+r*.06)+4*Math.sin(9*a-r*.042)+3*Math.sin(17*a+r*.09)+2*Math.cos(26*a))+(r>160?(r-160)*.11:0)
 }
 // Small cells around the camera keep the near plane clear in the CPU renderer.
 for(let x=-60;x<60;x+=4)for(let z=-60;z<60;z+=4){
  quad(grass,[x,grade,z],[x,grade,z+4],[x+4,grade,z+4],[x+4,grade,z])
 }
 const rings=[55,61,69,78,91,108,127,150,174,203,245,300]
 for(let j=1;j<rings.length;j++){
  const point=(i,r)=>polar(i*tau/128,r,terrain(r,i*tau/128))
  const inner=rings[j-1],outer=rings[j]
  const color=['819957','809756','748f50','69864e','5c804d','52784d','4d7357','507563','547c70','638687','7e9da1'][j-1]
  for(let i=0;i<128;i++)quad(color,point(i,inner),point(i,outer),point(i+1,outer),point(i+1,inner))
 }
 function mound(x,y,z,w,h,color,sides=7){
  const top=[x,y+h,z],bottom=[x,y-h*.76,z]
  const points=[]
  for(let i=0;i<sides;i++){
   const a=i*tau/sides
   points.push([x+w*Math.sin(a),y+h*(random()-.5)*.38,z+w*Math.cos(a)])
  }
  for(let i=0;i<sides;i++){
   const a=points[i],b=points[(i+1)%sides]
   const shoulder=point=>[x+(point[0]-x)*.68,y+h*.72,z+(point[2]-z)*.68]
   const first=shoulder(a),second=shoulder(b)
   quad(color,a,b,second,first)
   triangle(color,first,second,top)
   triangle(color,b,a,bottom)
  }
 }
 function tree(x,y,z,h,near){
  const w=h*(.235+.085*random())
  const top=y+h*.7
  if(near){
   for(let i=0;i<5;i++){
    const point=(j,level)=>[x+w*.085*Math.sin(j*tau/5),level,z+w*.085*Math.cos(j*tau/5)]
    quad('644834',point(i,y),point(i+1,y),point(i+1,top),point(i,top))
   }
   mound(x,y+.025,z,w*.98,.045,'566e39',9)
   for(let i=0;i<3;i++){
    const a=i*tau/3+random()
    mound(x+.51*w*Math.sin(a),top-.11*h,z+.51*w*Math.cos(a),w*.72,h*.23,pick(leaves.slice(0,4)))
   }
  }
  mound(x,top,z,w,h*.36,pick(leaves),near?8:5)
 }
 // Garden walks form a loop around the exhibition hall and the fountain plaza.
 function path(x0,z0,x1,z1,color='d8c6a7',dy=.009){
  const y=grade+dy
  quad(color,[x0,y,z0],[x0,y,z1],[x1,y,z1],[x1,y,z0])
 }
 for(const d of [-1,1]){
  path(d*20,-18,d*23,36)
  path(d*18,-4,d*20,0)
  for(let j=0;j<11;j++){
   const z=-15+j*4.8
   tree(d*(26+random()*2),grade,z,4.6+random()*3,true)
   for(let k=0;k<4;k++)mound(d*24,grade+.39,z+k*1.2,.85,.66,pick(leaves))
  }
 }
 path(-23,-18,23,-15)
 path(-3,-15,3,-12)
 path(-23,36,23,38.5)
 path(-3.5,38.5,3.5,51)
 for(const sign of [-1,1]){
  for(let i=-5;i<=5;i++){
   const x=i*4.5
   if(sign===1&&Math.abs(x)<7)continue
   tree(x,grade,sign===1?41+random()*2:-23-random()*2,4.8+random()*3,true)
  }
 }
 for(let i=0;i<140;i++){
  const a=i*tau/140
  const r=45+random()*9
  const [x,y,z]=polar(a,r,grade)
  if(z>0&&Math.abs(x)<9)continue
  tree(x,y,z,4+random()*7,true)
 }
 for(let i=0;i<720;i++){
  const a=random()*tau,r=58+random()*68
  const [x,y,z]=polar(a,r,terrain(r,a))
  tree(x,y-1,z,7+random()*10,false)
 }
 return Array.from(groups,([color,group])=>{
  const count=group.pos.length/3
  const wide=count>65535
  const indices=wide?new Uint32Array(count):new Uint16Array(count)
  for(let i=0;i<count;i++)indices[i]=i
  const rgb=color.match(/../g).map(hex=>(parseInt(hex,16)/255)**2.2)
  return {name:'Park_'+color,mat:'park',baseColorFactor:[...rgb,1],metallicFactor:0,
   pos:new Float32Array(group.pos),normal:new Float32Array(group.normal),indices,wide}
 })
}

const meshes=[{"name": "Hall_sand", "mat": "sand", "baseColorFactor": [0.7372047873606051, 0.6800203421720954, 0.5859729839496614, 1], "metallicFactor": 0.02, "wide": false, "pos": [0, 19080], "normal": [76320, 19080], "indices": [152640, 7632]}, {"name": "Hall_tile", "mat": "tile", "baseColorFactor": [0.8512516451845149, 0.8277257944550337, 0.7742273142184416, 1], "metallicFactor": 0.02, "wide": false, "pos": [167904, 20760], "normal": [250944, 20760], "indices": [333984, 9120]}, {"name": "Hall_chalk", "mat": "chalk", "baseColorFactor": [0.9743002023888613, 0.9573695761995268, 0.907547199521614, 1], "metallicFactor": 0.02, "wide": false, "pos": [352224, 22824], "normal": [443520, 22824], "indices": [534816, 10224]}, {"name": "Hall_wood", "mat": "wood", "baseColorFactor": [0.6054842999109072, 0.348864834082879, 0.16364067148528988, 1], "metallicFactor": 0.02, "wide": false, "pos": [555264, 30840], "normal": [678624, 30840], "indices": [801984, 12336]}, {"name": "Front_chalk", "mat": "chalk", "baseColorFactor": [0.9743002023888613, 0.9573695761995268, 0.907547199521614, 1], "metallicFactor": 0.02, "wide": false, "pos": [826656, 7944], "normal": [858432, 7944], "indices": [890208, 3600]}, {"name": "Hall_metal", "mat": "metal", "baseColorFactor": [0.12752977781342206, 0.15105804687051058, 0.1390224537347025, 1], "metallicFactor": 0.46, "wide": false, "pos": [897408, 35136], "normal": [1037952, 35136], "indices": [1178496, 14592]}, {"name": "Hall_oak", "mat": "oak", "baseColorFactor": [0.37867625092984036, 0.1668722718907655, 0.06381487094867724, 1], "metallicFactor": 0.02, "wide": false, "pos": [1207680, 23424], "normal": [1301376, 23424], "indices": [1395072, 9600]}, {"name": "Hall_glass", "mat": "glass", "baseColorFactor": [0.1332085131842997, 0.2631747163984916, 0.2888159727972186, 0.34], "metallicFactor": 0.02, "wide": false, "pos": [1414272, 3360], "normal": [1427712, 3360], "indices": [1441152, 1416]}, {"name": "Hall_light", "mat": "light", "baseColorFactor": [1.0, 0.8512516451845149, 0.5295232224172772, 1], "metallicFactor": 0.02, "wide": false, "pos": [1443984, 8736], "normal": [1478928, 8736], "indices": [1513872, 4032]}, {"name": "Hall_paper", "mat": "paper", "baseColorFactor": [1.0, 0.9913928435929399, 0.940600707035753, 1], "metallicFactor": 0.02, "wide": false, "pos": [1521936, 10560], "normal": [1564176, 10560], "indices": [1606416, 4224]}, {"name": "Hall_ink", "mat": "ink", "baseColorFactor": [0.1247409453870513, 0.13035227805624436, 0.12198571316961948, 1], "metallicFactor": 0.02, "wide": false, "pos": [1614864, 44160], "normal": [1791504, 44160], "indices": [1968144, 17664]}, {"name": "Hall_gold", "mat": "gold", "baseColorFactor": [1.0, 0.4761772653974402, 0.006040593654849813, 1], "metallicFactor": 0.46, "wide": false, "pos": [2003472, 36480], "normal": [2149392, 36480], "indices": [2295312, 14592]}, {"name": "Hall_fabric", "mat": "fabric", "baseColorFactor": [0.48776520187781053, 0.5542270877660852, 0.4423229488192018, 1], "metallicFactor": 0.02, "wide": false, "pos": [2324496, 21120], "normal": [2408976, 21120], "indices": [2493456, 8448]}, {"name": "Hall_black", "mat": "black", "baseColorFactor": [0.010397802292555288, 0.016067700890886875, 0.016988052089250045, 1], "metallicFactor": 0.02, "wide": false, "pos": [2510352, 3840], "normal": [2525712, 3840], "indices": [2541072, 1536]}, {"name": "Hall_green", "mat": "green", "baseColorFactor": [0.05637409755197975, 0.1247409453870513, 0.0697270844425988, 1], "metallicFactor": 0.02, "wide": false, "pos": [2544144, 1920], "normal": [2551824, 1920], "indices": [2559504, 768]}, {"name": "Hall_sage", "mat": "sage", "baseColorFactor": [0.18014428915439032, 0.28445206156002445, 0.12752977781342206, 1], "metallicFactor": 0.02, "wide": false, "pos": [2561040, 3840], "normal": [2576400, 3840], "indices": [2591760, 1536]}, {"name": "Hall_lime", "mat": "lime", "baseColorFactor": [0.36360389792055325, 0.4819522370506978, 0.23099812432326744, 1], "metallicFactor": 0.02, "wide": false, "pos": [2594832, 960], "normal": [2598672, 960], "indices": [2602512, 384]}, {"name": "Front_glass", "mat": "glass", "baseColorFactor": [0.1332085131842997, 0.2631747163984916, 0.2888159727972186, 0.34], "metallicFactor": 0.02, "wide": false, "pos": [2603280, 1440], "normal": [2609040, 1440], "indices": [2614800, 684]}, {"name": "Front_metal", "mat": "metal", "baseColorFactor": [0.12752977781342206, 0.15105804687051058, 0.1390224537347025, 1], "metallicFactor": 0.46, "wide": false, "pos": [2616168, 120], "normal": [2616648, 120], "indices": [2617128, 48]}, {"name": "Front_shadow", "mat": "shadow", "baseColorFactor": [0.030256518852388652, 0.05818717747368544, 0.06381487094867724, 1], "metallicFactor": 0.02, "wide": false, "pos": [2617224, 32784], "normal": [2748360, 32784], "indices": [2879496, 13536]}, {"name": "Front_black", "mat": "black", "baseColorFactor": [0.010397802292555288, 0.016067700890886875, 0.016988052089250045, 1], "metallicFactor": 0.02, "wide": false, "pos": [2906568, 1080], "normal": [2910888, 1080], "indices": [2915208, 504]}, {"name": "Front_soffit", "mat": "soffit", "baseColorFactor": [0.4478708418004099, 0.2631747163984916, 0.11926401300504741, 1], "metallicFactor": 0.02, "wide": false, "pos": [2916216, 4224], "normal": [2933112, 4224], "indices": [2950008, 2112]}, {"name": "Front_tile", "mat": "tile", "baseColorFactor": [0.8512516451845149, 0.8277257944550337, 0.7742273142184416, 1], "metallicFactor": 0.02, "wide": false, "pos": [2954232, 4224], "normal": [2971128, 4224], "indices": [2988024, 2112]}, {"name": "Front_wood", "mat": "wood", "baseColorFactor": [0.6054842999109072, 0.348864834082879, 0.16364067148528988, 1], "metallicFactor": 0.02, "wide": false, "pos": [2992248, 7800], "normal": [3023448, 7800], "indices": [3054648, 3120]}, {"name": "Front_oak", "mat": "oak", "baseColorFactor": [0.37867625092984036, 0.1668722718907655, 0.06381487094867724, 1], "metallicFactor": 0.02, "wide": false, "pos": [3060888, 4560], "normal": [3079128, 4560], "indices": [3097368, 1824]}, {"name": "Front_light", "mat": "light", "baseColorFactor": [1.0, 0.8512516451845149, 0.5295232224172772, 1], "metallicFactor": 0.02, "wide": false, "pos": [3101016, 120], "normal": [3101496, 120], "indices": [3101976, 48]}, {"name": "Front_gold", "mat": "gold", "baseColorFactor": [1.0, 0.4761772653974402, 0.006040593654849813, 1], "metallicFactor": 0.46, "wide": false, "pos": [3102072, 480], "normal": [3103992, 480], "indices": [3105912, 192]}, {"name": "Hall_slate", "mat": "slate", "baseColorFactor": [0.13035227805624436, 0.1904628788224093, 0.19397216704809314, 1], "metallicFactor": 0.02, "wide": false, "pos": [3106296, 3648], "normal": [3120888, 3648], "indices": [3135480, 1824]}, {"name": "Hall_shadow", "mat": "shadow", "baseColorFactor": [0.030256518852388652, 0.05818717747368544, 0.06381487094867724, 1], "metallicFactor": 0.02, "wide": false, "pos": [3139128, 3648], "normal": [3153720, 3648], "indices": [3168312, 1824]}, {"name": "Garden_tile", "mat": "tile", "baseColorFactor": [0.8512516451845149, 0.8277257944550337, 0.7742273142184416, 1], "metallicFactor": 0.02, "wide": false, "pos": [3171960, 10560], "normal": [3214200, 10560], "indices": [3256440, 4224]}, {"name": "Garden_sand", "mat": "sand", "baseColorFactor": [0.7372047873606051, 0.6800203421720954, 0.5859729839496614, 1], "metallicFactor": 0.02, "wide": false, "pos": [3264888, 4080], "normal": [3281208, 4080], "indices": [3297528, 1632]}, {"name": "Garden_water", "mat": "water", "baseColorFactor": [0.15415226081216518, 0.38891025653905886, 0.39408312608282897, 1], "metallicFactor": 0.02, "wide": false, "pos": [3300792, 2640], "normal": [3311352, 2640], "indices": [3321912, 1056]}, {"name": "Garden_chalk", "mat": "chalk", "baseColorFactor": [0.9743002023888613, 0.9573695761995268, 0.907547199521614, 1], "metallicFactor": 0.02, "wide": false, "pos": [3324024, 9600], "normal": [3362424, 9600], "indices": [3400824, 3840]}, {"name": "Garden_green", "mat": "green", "baseColorFactor": [0.05637409755197975, 0.1247409453870513, 0.0697270844425988, 1], "metallicFactor": 0.02, "wide": false, "pos": [3408504, 11520], "normal": [3454584, 11520], "indices": [3500664, 4608]}, {"name": "Garden_sage", "mat": "sage", "baseColorFactor": [0.18014428915439032, 0.28445206156002445, 0.12752977781342206, 1], "metallicFactor": 0.02, "wide": false, "pos": [3509880, 9120], "normal": [3546360, 9120], "indices": [3582840, 3648]}, {"name": "Garden_lime", "mat": "lime", "baseColorFactor": [0.36360389792055325, 0.4819522370506978, 0.23099812432326744, 1], "metallicFactor": 0.02, "wide": false, "pos": [3590136, 3840], "normal": [3605496, 3840], "indices": [3620856, 1536]}, {"name": "Garden_oak", "mat": "oak", "baseColorFactor": [0.37867625092984036, 0.1668722718907655, 0.06381487094867724, 1], "metallicFactor": 0.02, "wide": false, "pos": [3623928, 3936], "normal": [3639672, 3936], "indices": [3655416, 1776]}, {"name": "Garden_black", "mat": "black", "baseColorFactor": [0.010397802292555288, 0.016067700890886875, 0.016988052089250045, 1], "metallicFactor": 0.02, "wide": false, "pos": [3658968, 2880], "normal": [3670488, 2880], "indices": [3682008, 1152]}, {"name": "Garden_light", "mat": "light", "baseColorFactor": [1.0, 0.8512516451845149, 0.5295232224172772, 1], "metallicFactor": 0.02, "wide": false, "pos": [3684312, 2880], "normal": [3695832, 2880], "indices": [3707352, 1152]}, {"name": "Garden_gold", "mat": "gold", "baseColorFactor": [1.0, 0.4761772653974402, 0.006040593654849813, 1], "metallicFactor": 0.46, "wide": false, "pos": [3709656, 11520], "normal": [3755736, 11520], "indices": [3801816, 5760]}]
let loc,shadowMap,shadowBuffer,reflection,shadowKey
function setupGPU(){
gl=canvas.getContext('webgl2',{antialias:true,preserveDrawingBuffer:false})
if(!gl)throw Error('ต้องเปิด WebGL 2 ในเบราว์เซอร์เพื่อเล่น')
const program=gl.createProgram()
function shader(type,source){
 const sh=gl.createShader(type)
 gl.shaderSource(sh,'#version 300 es\n'+source)
 gl.compileShader(sh)
 if(!gl.getShaderParameter(sh,gl.COMPILE_STATUS))throw Error(gl.getShaderInfoLog(sh))
 gl.attachShader(program,sh)
}
shader(gl.VERTEX_SHADER,`
layout(location=0)in vec3 vertex;
layout(location=2)in vec4 tint;
layout(location=3)in float joint;
uniform mat4 bones[38];
uniform highp int kind;
uniform float lift;
out vec4 T;
layout(location=1)in vec3 normal;
uniform vec3 eye,forward,right,up;
uniform vec2 scale;
out vec3 P,N;
uniform highp int passID;
uniform float plane;
uniform vec2 slope;
void main(){
 vec3 pos=vertex;N=normal;T=tint;
 if(kind==1){mat4 m=bones[int(joint)];pos=(m*vec4(vertex,1.)).xyz;N=mat3(m)*normal;}
 if(kind==3)pos.y+=lift;
 P=pos;
 if(passID==1){
  gl_Position=vec4((pos.xz-pos.y*slope)/48.,.75-pos.y*.10,1.);
  return;
 }
 vec3 point=pos;
 if(passID==2)point.y=2.*plane-pos.y;
 vec3 q=point-eye;
 float z=dot(q,forward);
 gl_Position=vec4(dot(q,right)*scale.x,dot(q,up)*scale.y,z*1.0002-.10001,z);
}`)
shader(gl.FRAGMENT_SHADER,`
precision highp float;
in vec3 P,N;
in vec4 T;
uniform sampler2D art;
uniform highp int kind;
uniform vec3 foot;
uniform vec3 eye;
uniform vec4 color;
uniform float isWater;
uniform float sun,warm,metal,emit,exposure,shade,reflectivity,plane;
uniform highp int passID;
uniform vec2 slope,viewport;
uniform highp sampler2D shadowTex;
uniform sampler2D mirrorTex;
float visibility(vec3 p){
 vec2 uv=(p.xz-p.y*slope)/96.+.5;
 float depth=.875-p.y*.05;
 float lit=0.;
 vec2 stepUV=1./vec2(textureSize(shadowTex,0));
 for(int x=-1;x<=1;x++)for(int y=-1;y<=1;y++){
  lit+=step(depth-.004,texture(shadowTex,uv+vec2(x,y)*stepUV).r);
 }
 return mix(1.,lit/9.,shade);
}
out vec4 frag;
float pool(vec3 v){return 1./(1.+dot(v,v));}
void main(){
 if(passID==1){frag=vec4(1.);return;}
 if(passID==2&&P.y<=plane+.01)discard;
 if(kind==2){frag=texture(art,T.xy);return;}
 vec3 n=normalize(N),v=normalize(eye-P);
 if(dot(v,n)<0.)n=-n;
 float outside=max(smoothstep(11.8,12.25,abs(P.z)),max(smoothstep(17.7,18.,abs(P.x)),smoothstep(11.5,11.8,P.y)));
 vec3 L=normalize(vec3(slope.x,1.,slope.y));
 float light=mix(visibility(P),1.,smoothstep(35.,46.,length(P.xz)));
 float direct=max(dot(n,L),0.);
 float spec=pow(max(dot(n,normalize(L+v)),0.),32.);
 vec3 q=abs(P);
 float floorY=mod(max(P.y,0.),6.);
 float side=pool(vec3(q.x-16.4,floorY-4.6,mod(P.z,6.)-3.));
 float chandelier=pool(vec3(P.x*.4,(P.y-8.)*.4,(P.z-2.)*.4));
 float facade=pool(vec3(min(abs(q.x-5.6),min(abs(q.x-11.2),abs(q.x-16.7))),P.y*.55,P.z-13.));
 float lamps=pool(vec3(q.x-9.6,P.y-3.6,mod(P.z-13.5,7.)-3.5));
 float archDistance=abs(P.y-5.13)+3.8;
 float archLight=exp(-3.2*abs(archDistance-3.8)-1.7*abs(P.z-12.91));
 float uplight=pool(vec3(min(abs(q.x-4.35),abs(q.x-16.65))*1.95,P.y*.65,(P.z-13.)*1.7));
 float cornice=exp(-2.7*abs(P.y-10.78)-2.*abs(P.z-12.54));
 float displayLight=exp(-abs(floorY-4.66)-abs(q.x-17.25));
 float glow=(1.-outside)*(.25+side*2.4+chandelier*1.45+displayLight*2.4)+facade*.36+lamps*.25+.55*archLight+uplight*.44+cornice*.16;
 vec3 gold=vec3(1.,.76,.47);
 vec3 illum=vec3(.055,.065,.11)+sun*(vec3(.36,.43,.56)+mix(vec3(1.45,.63,.26),vec3(1.,.91,.79),smoothstep(.2,.94,sun))*direct*light)*mix(.67,1.,outside);
 illum+=gold*warm*glow*(.78+.22*n.y);
 vec3 c=(kind==1?T.rgb*(illum*.72+vec3(.32)):color.rgb*illum)+metal*spec*(sun*light+warm*.36)*vec3(1.,.78,.45)+emit*warm*gold*3.;
 c+=gold*warm*(.032*glow+.1*lamps);
 if(reflectivity>0.&&n.y>.95){
  vec2 tile=P.xz;
  float vein=sin(tile.x*3.8+tile.y*2.1+sin(tile.y*2.7+sin(tile.x*2.))*1.2+sin(tile.x*5.+tile.y*3.)*.31);
  c*=1.-.115*pow(abs(vein),18.)+.036*sin(tile.x+tile.y*1.75);
 }
 if(color.a<.9){
  float fresnel=pow(1.-abs(dot(n,v)),3.);
  c=mix(c,vec3(.13,.26,.30)*(.34+sun),.52)+fresnel*vec3(.24,.38,.43);
 }
 float contact=exp(-max(0.,floorY)*3.2);
 if(abs(n.y)<.3&&P.y>0.)c*=1.-.32*contact;
 if(metal>.5)c+=metal*vec3(.38,.21,.065)*(.4+sun)*pow(1.-abs(dot(n,v)),2.);
 if(kind!=1 && n.y>.5)c*=1.-.55*exp(-dot(P.xz-foot.xz,P.xz-foot.xz)*5.-abs(P.y-foot.y)*2.);
 vec3 mapped=pow(1.-exp(-c*1.55*exposure),vec3(.4545));
 if(passID==0&&reflectivity>0.&&abs(P.y-mix(plane,-.4475,isWater))<.035&&n.y>.95){
  vec2 uv=gl_FragCoord.xy/viewport;
  vec3 reflected=texture(mirrorTex,uv).rgb;
  mapped=mix(mapped,reflected,reflectivity*(.28+.62*pow(1.-abs(v.y),2.)));
 }
 float haze=smoothstep(48.,245.,length(P.xz));
 vec3 mist=mix(vec3(.083,.132,.20),vec3(.79,.87,.93),min(sun,1.));
 frag=vec4(mix(mapped,mist,haze),color.a);
}`)
gl.linkProgram(program)
if(!gl.getProgramParameter(program,gl.LINK_STATUS))throw Error(gl.getProgramInfoLog(program))
gl.useProgram(program)
const locations={};loc=k=>locations[k]??=gl.getUniformLocation(program,k)
// upload after binding
upload=function(m){
 m.vao=gl.createVertexArray()
 gl.bindVertexArray(m.vao)
 for(const [i,data] of [m.pos,m.normal].entries()){
  gl.bindBuffer(gl.ARRAY_BUFFER,gl.createBuffer())
  gl.bufferData(gl.ARRAY_BUFFER,data,gl.STATIC_DRAW)
  gl.enableVertexAttribArray(i)
  gl.vertexAttribPointer(i,3,gl.FLOAT,false,0,0)
 }
 gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER,gl.createBuffer())
 gl.bufferData(gl.ELEMENT_ARRAY_BUFFER,m.indices,gl.STATIC_DRAW)
}
for(const m of meshes)upload(m)
gl.uniform1i(loc('art'),2)
shadowBuffer=gl.createFramebuffer()
shadowMap=gl.createTexture()
reflection=gl.createTexture()
for(const [unit,tex] of [[0,shadowMap],[1,reflection]]){
 gl.activeTexture(gl.TEXTURE0+unit)
 gl.bindTexture(gl.TEXTURE_2D,tex)
 gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MIN_FILTER,unit?gl.LINEAR:gl.NEAREST)
 gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MAG_FILTER,unit?gl.LINEAR:gl.NEAREST)
 for(const edge of [gl.TEXTURE_WRAP_S,gl.TEXTURE_WRAP_T])gl.texParameteri(gl.TEXTURE_2D,edge,gl.CLAMP_TO_EDGE)
 gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,1,1,0,gl.RGBA,gl.UNSIGNED_BYTE,null)
}
gl.uniform1i(loc('shadowTex'),0)
gl.uniform1i(loc('mirrorTex'),1)
gl.activeTexture(gl.TEXTURE2)
 gl.bindTexture(gl.TEXTURE_2D,reflection)
 gl.enable(gl.DEPTH_TEST)
gl.enable(gl.BLEND)
gl.blendFuncSeparate(gl.SRC_ALPHA,gl.ONE_MINUS_SRC_ALPHA,gl.ONE,gl.ONE_MINUS_SRC_ALPHA)
}

function geom(mat,pos,normal,indices,color,kind=0){
 const m={mat,name:mat,pos:new Float32Array(pos),normal:new Float32Array(normal),indices:new Uint16Array(indices),baseColorFactor:color,metallicFactor:.06,kind}
 meshes.push(m);return m
}
function box(x,y,z,w,h,d,col,kind=0,mat='frame'){
 const p=[],n=[],idx=[]
 for(let i=0;i<3;i++)for(const side of [-1,1]){
  const j=(i+1)%3,k=(i+2)%3,t=p.length/3
  for(const [a,b] of [[-1,-1],[1,-1],[1,1],[-1,1]]){
   let unit=[0,0,0];unit[i]=side;n.push(...unit);unit[j]=a;unit[k]=b
   p.push(x+unit[0]*w/2,y+unit[1]*h/2,z+unit[2]*d/2)
  }
  idx.push(t,t+1,t+2,t,t+2,t+3)
 }
 return geom(mat,p,n,idx,col,kind)
}
const brass=[.85,.47,.11,1],dark=[.06,.09,.095,1],frames=[]
function furnish(){
 box(0,-.09,-6.72,2.82,.18,2.56,brass,3)
 box(0,.012,-6.72,2.65,.024,2.42,dark,3)
 for(const side of [-1,1]){
  box(side*3.1,6.52,-8,3.45,1.04,.04,[.16,.28,.3,.32],0,'glass')
  box(side*3.1,7.07,-8,3.45,.07,.08,dark)
  box(side*1.43,5.66,-6.72,.04,11.32,2.55,[.16,.28,.3,.32],0,'glass')
  for(const z of [-5.45,-7.97])box(side*1.43,5.67,z,.11,11.34,.11,brass)
  for(const y of [0,6]){
   box(side*1.32,y+1.4,y?-8.07:-5.37,.19,.52,.14,[1,.72,.2,1],0,'light')
   for(const z of [0,-5.7,5.7]){
    const x=side*16.22,h=y+2.47
    box(side*16.34,h,z,.14,3.64,4.55,dark)
    box(side*16.26,h,z,.03,3.5,4.41,brass)
    let m=geom('certificate',[x,h+1.68,z-side*2.13,x,h+1.68,z+side*2.13,x,h-1.68,z+side*2.13,x,h-1.68,z-side*2.13],Array(4).fill([-side,0,0]).flat(),[0,1,2,0,2,3],[1,1,1,1],2)
    frames.push({m,x,y,z,side})
   }
  }
 }
}
function attribute(m,i,data,size,type,normalized=false,stride=0){
 gl.bindVertexArray(m.vao);gl.bindBuffer(gl.ARRAY_BUFFER,gl.createBuffer())
 gl.bufferData(gl.ARRAY_BUFFER,data,gl.STATIC_DRAW);gl.enableVertexAttribArray(i)
 gl.vertexAttribPointer(i,size,type,normalized,stride,0)
}
function showPage(){
 const token=++epoch
 const pages=Math.max(1,Math.ceil(ENTRIES.length/12))
 $('pages').hidden=pages<2;$('pages').textContent='ชุด '+(page+1)+'/'+pages+' ›'
 frames.slice().sort((a,b)=>a.y-b.y||b.z-a.z).forEach((f,i)=>{
  const e=f.entry=ENTRIES[page*12+i]
  function display(im){
   if(epoch!==token)return
   const c=document.createElement('canvas');c.width=864;c.height=682
   const g=c.getContext('2d');g.fillStyle='#f4f1e9';g.fillRect(0,0,864,682)
   const ratio=im?im.naturalWidth/im.naturalHeight:({portrait:.707,ratio34:.75,square:1}[e?.shape]||1.414)
   const w=Math.min(796,592*ratio),h=w/ratio,x=432-w/2,y=329-h/2
   g.fillStyle='#fff';g.shadowBlur=16;g.shadowColor='#0004';g.fillRect(x,y,w,h);g.shadowBlur=0
   g.textAlign='center';g.fillStyle='#263938';g.font='bold 38px sans-serif'
   if(im)g.drawImage(im,x,y,w,h)
   else g.fillText(e?.title||'suu',432,330,w*.9)
   g.font='24px sans-serif';g.fillText(e?.title||'พื้นที่จัดแสดง',432,662,800)
   gl.activeTexture(gl.TEXTURE2);gl.bindTexture(gl.TEXTURE_2D,f.m.tex)
   gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,gl.RGBA,gl.UNSIGNED_BYTE,c)
   gl.texParameteri(gl.TEXTURE_2D,gl.TEXTURE_MIN_FILTER,gl.LINEAR_MIPMAP_LINEAR);gl.generateMipmap(gl.TEXTURE_2D)
  }
  display()
  if(e?.image){const im=new Image();if(/^(https?:)?\/\//i.test(e.image))im.crossOrigin='anonymous'
   im.onload=()=>{try{display(im)}catch{display()}};im.src=e.image}
 })
}
function selectModel(){
 const m=cast[chosen]
 if(!m.vao){
  m.kind=1;m.mat=m.name='player';m.baseColorFactor=[1,1,1,1];m.metallicFactor=0
  upload(m);attribute(m,2,m.color,4,gl.UNSIGNED_BYTE,true)
  attribute(m,3,m.joints,1,m.joints.BYTES_PER_ELEMENT===1?gl.UNSIGNED_BYTE:gl.UNSIGNED_SHORT,false,m.joints.BYTES_PER_ELEMENT*4)
 }
 meshes[meshes.indexOf(avatar)]=m;avatar=m
}
const matrices=new Float32Array(38*16)
function skin(){
 const facing=[0,Math.sin(P.face/2),0,Math.cos(P.face/2)]
 const bones=pose(avatar,P.clip,P.t)
 bones.forEach(({q,center},i)=>{
  const rot=multiply(facing,q),loc=rotate(facing,center),pivot=rotate(rot,avatar.bones[i].bind)
  const axes=[[1,0,0],[0,1,0],[0,0,1]].flatMap(axis=>[...rotate(rot,axis).map(v=>v*.88),0])
  matrices.set([...axes,...loc.map((v,j)=>(v-pivot[j])*.88+[P.x,P.y,P.z][j]),1],16*i)
 })
 gl.uniformMatrix4fv(loc('bones[0]'),false,matrices)
 gl.uniform1f(loc('lift'),lift);gl.uniform3f(loc('foot'),P.x,P.y,P.z)
}
function draw(exporting=false){
 const quality=+$('quality').value,mode=P.z>11.9?0:2,day=amount('sun')
 const ratio=exporting?2048/Math.max(innerWidth,innerHeight):Math.min(devicePixelRatio||1,[900,1450,2300][quality]/Math.max(innerWidth,innerHeight))
 const w=Math.round(innerWidth*ratio),h=Math.round(innerHeight*ratio)
 if(canvas.width!==w||canvas.height!==h){canvas.width=w;canvas.height=h}
 const {yaw,pitch}=view,a=Math.sin(yaw),b=Math.cos(yaw),u=Math.sin(pitch),v=Math.cos(pitch)
 const f=[-a*v,-u,-b*v],right=[b,0,-a],up=[-a*u,v,-b*u],focus=1.62
 const center=[P.x,P.y+1.32,P.z]
 let eye=center
 for(let d=.12;d<=view.dist;d+=.09){
  const q=center.map((x,i)=>x-d*f[i])
  if(blockedCamera(...q))break
  eye=q
 }
 closeCamera=Math.hypot(...eye.map((x,i)=>x-center[i]))<.6
 skin()
  const slope=[-.52,1.95-.98*Math.min(day,1)]
 gl.uniform2f(loc('slope'),...slope)
 gl.uniform2f(loc('viewport'),w,h)
 gl.uniform1f(loc('exposure'),amount('exposure'))
 gl.uniform1f(loc('shade'),amount('shade'))
 gl.uniform1f(loc('plane'),mode===0||mode===3?-.92:0)
 const key=[quality,day,mode===1].join('/')
 if(shadowKey!==key){
  const resolution=[512,1024,2048][quality]
  gl.activeTexture(gl.TEXTURE0)
  gl.bindTexture(gl.TEXTURE_2D,shadowMap)
  gl.texImage2D(gl.TEXTURE_2D,0,gl.DEPTH_COMPONENT24,resolution,resolution,0,gl.DEPTH_COMPONENT,gl.UNSIGNED_INT,null)
  gl.bindFramebuffer(gl.FRAMEBUFFER,shadowBuffer)
  gl.framebufferTexture2D(gl.FRAMEBUFFER,gl.DEPTH_ATTACHMENT,gl.TEXTURE_2D,shadowMap,0)
  gl.drawBuffers([gl.NONE])
  gl.readBuffer(gl.NONE)
  if(gl.checkFramebufferStatus(gl.FRAMEBUFFER)!==gl.FRAMEBUFFER_COMPLETE)throw Error('Shadow map')
  gl.uniform1i(loc('shadowTex'),1)
  gl.viewport(0,0,resolution,resolution)
  gl.depthMask(true)
  gl.clear(gl.DEPTH_BUFFER_BIT)
  paint(1)
  gl.bindFramebuffer(gl.FRAMEBUFFER,null)
  gl.uniform1i(loc('shadowTex'),0)
  shadowKey=key
 }
 gl.viewport(0,0,w,h)
 gl.clearColor(.31+.43*day,.42+.45*day,.58+.39*day,1)
 gl.uniform3fv(loc('eye'),eye)
 gl.uniform3fv(loc('forward'),f)
 gl.uniform3fv(loc('right'),right)
 gl.uniform3fv(loc('up'),up)
 gl.uniform2f(loc('scale'),focus*h/w,focus)
 gl.uniform1f(loc('sun'),day)
 gl.uniform1f(loc('warm'),warm.value/100)
 if(amount('mirror')>0){
  paint(2)
  gl.activeTexture(gl.TEXTURE1)
  gl.bindTexture(gl.TEXTURE_2D,reflection)
  gl.copyTexImage2D(gl.TEXTURE_2D,0,gl.RGBA,0,0,w,h,0)
 }
 paint(0)
 
}
function paint(pass){
 gl.uniform1i(loc('passID'),pass)
 gl.depthMask(true)
 if(pass!==1)gl.clear(gl.COLOR_BUFFER_BIT|gl.DEPTH_BUFFER_BIT)
 for(const m of meshes){
  if(pass===1&&m.kind)continue
  gl.uniform1i(loc('kind'),m.kind||0)
  if(m.kind===2){gl.activeTexture(gl.TEXTURE2);gl.bindTexture(gl.TEXTURE_2D,m.tex)}
  if(m.kind===1&&closeCamera)continue
  if(pass===1&&m.mat==='glass')continue
  gl.uniform1f(loc('isWater'),Number(m.mat==='water'))
  gl.uniform1f(loc('reflectivity'),m.mat==='water'?Math.min(.8,amount('mirror')*3):m.mat==='tile'?amount('mirror'):0)
  gl.depthMask(m.mat!=='glass')
  gl.uniform4fv(loc('color'),m.baseColorFactor||[1,1,1,1])
  gl.uniform1f(loc('metal'),m.metallicFactor??1)
  gl.uniform1f(loc('emit'),Number(m.mat==='light'))
  gl.bindVertexArray(m.vao)
  gl.drawElements(gl.TRIANGLES,m.indices.length,m.wide?gl.UNSIGNED_INT:gl.UNSIGNED_SHORT,0)
 }
}

function blockedCamera(x,y,z){
 const a=Math.abs(x)
 if(y<-.78||y>11.15)return true
 if(z>11.9&&y<ground(x,z,0)+.16)return true
 if(z>10.47&&z<11.04&&(a>1.84||y>3.4))return true
 if(z<10.5&&(a>16.05||z< -9.88||y<.12))return true
 if((a>7.53||Math.abs(z)>7.89)&&z<11&&y>5.25&&y<6.19)return true
 if(a>4.76&&a<7.69&&Math.abs(z)<8&&y<(8-z)*.375+.28)return true
 if(Math.abs(a-9)<.35&&[-8,-2,4,9].some(t=>Math.abs(z-t)<.36))return true
 return false
}
function ground(x,z,level){
 const a=Math.abs(x)
 if(z>11.9)return -clamp(Math.floor((z-12.12)/.65),0,6)*.92/6
 if(a>=4.85&&a<=7.59&&z>=-8&&z<=8)return Math.min(6,Math.ceil((8-z)*2.25)/6)
 return level>3?6:0
}
function allowed(x,z,old){
 const a=Math.abs(x),b=Math.abs(old.x)
 if(z>34||z< -9.39||a>15.87)return false
 if(z>10.12){
  if(old.floor>3)return false
  if(z<11.99)return a<1.53
  return a<4.68 || (z>16.46&&z<28.6&&a<5.08)
 }
 if(old.z>10.12&&a>=1.53)return false
 if(a>14.04&&Math.abs(z-7.6)<1.15)return false
 if(Math.abs(a-9)<.57&&[-8,-2,4,9].some(t=>Math.abs(z-t)<.57))return false
 if(Math.abs(a-12.6)<2.6&&Math.abs(Math.abs(z)-4.6)<1.35)return false
 if(Math.abs(a-12.6)<1.46&&[6.59,-2.61].some(t=>Math.abs(z-t)<.89))return false
 if(Math.abs(z)<8.32&&(Math.abs(a-4.85)<.34||Math.abs(a-7.59)<.34))return false
 const stair=a>4.85&&a<7.59
 if(stair&&z<=8&&z>=-8){
  if(old.z>8&&old.floor>3||old.z< -8&&old.floor<3)return false
  return true
 }
 if(old.floor>3){
  if(!stair&&a<7.73&&Math.abs(z)<8.33&&!(a<1.03&&z<=-5.93))return false
  if(a>7.72&&a<8.11&&Math.abs(z)<8.28)return false
 }else{
  if(a<2.94&&Math.abs(z-.21)<1.52)return false
  if(a<1.85&&z< -5.09&&z> -8.39&&(a>1.02||z< -7.52))return false
  if(a<1.85&&z<=-8.39)return false
 }
 return true
}
P.floor=0
function move(dx,dz){
 const old={x:P.x,z:P.z,floor:P.floor}
 if(allowed(P.x+dx,P.z,old))P.x+=dx
 if(allowed(P.x,P.z+dz,old))P.z+=dz
 P.floor=ground(P.x,P.z,P.floor)
}
function stop(){keys.clear();looks.clear();joy.on=false;jumpReq=false;$('knob').style.transform=''}
function animate(clip){
 if(P.clip!==clip){P.clip=clip;P.t=0}
}
function update(dt){
 const k=c=>Number(keys.has(c)),inputX=joy.on?joy.x:k('KeyD')+k('ArrowRight')-k('KeyA')-k('ArrowLeft')
 const inputY=joy.on?joy.y:k('KeyW')+k('ArrowUp')-k('KeyS')-k('ArrowDown')
 const mag=Math.hypot(inputX,inputY),fast=joy.on?mag>.78:k('ShiftLeft')||k('ShiftRight')
 if(ride){
  ride.t=Math.min(1,ride.t+dt/2.9)
  const r=ride.t,s=r*r*(3-2*r)
  P.floor=lift=ride.from+(ride.to-ride.from)*s
  P.x=ride.x*(1-Math.min(1,r*6));P.z=ride.z+(-6.72-ride.z)*Math.min(1,r*6)
  if(r>=1){ride=null;P.busy=false;stop()}
 }else if(!P.busy){
  if(Math.abs(P.x)>2||P.z> -5.1||P.z< -8.38)lift=P.floor>3?6:0
  if(jumpReq&&P.jump===0)P.vy=6.4
  jumpReq=false;P.vy-=20*dt;P.jump=Math.max(0,P.jump+P.vy*dt)
  if(!P.jump)P.vy=0
  if(mag>.07){
   const angle=Math.atan2(inputX,inputY)-view.yaw
   const dx=Math.sin(angle),dz=-Math.cos(angle),dist=(fast?5.9:3.1)*dt*Math.min(mag,1)
   const n=Math.ceil(dist/.075)
   for(let j=0;j<n;j++)move(dx*dist/n,dz*dist/n)
   const diff=Math.atan2(dx,dz)-P.face
   P.face+=Math.atan2(Math.sin(diff),Math.cos(diff))*Math.min(1,dt*14)
  }
  animate(P.jump>0?2:mag>.07?(fast?2:1):0)
 }
 P.y=P.floor+P.jump
 P.t=(P.t+dt/avatar.clips[P.clip].duration)%1
 const inside=Math.abs(P.x)<1.05&&P.z< -5.8&&P.z> -7.75
 let best=null,bd=3.4
 for(const f of frames)if(f.entry&&Math.abs(f.y-P.floor)<.25){
  const d=Math.hypot(f.x-P.x,f.z-P.z)
  if(d<bd){best=f;bd=d}
 }
 P.near=inside?'lift':best
 $('act').classList.toggle('hidden',!P.near||P.busy||P.jump>0)
 $('act').querySelector('span').textContent=inside?(P.floor>3?'ลงชั้น 1':'ขึ้นชั้น 2'):'ดูผลงาน'
 $('act').querySelector('kbd').classList.toggle('hidden',coarse)
 const label=ride?'ลิฟต์กำลังเคลื่อนที่':inside?(P.floor>3?'ลิฟต์ • ออกทางผนังด้านหลัง':'ลิฟต์ • ออกทางเคาน์เตอร์'):P.z>11?'ลานหน้าอาคาร • เดินตรงเข้าประตู':P.floor>0&&P.floor<6?'บันได':('ชั้น '+(P.floor>3?2:1)+'  ·  '+ENTRIES.length+' ผลงาน'+(Math.abs(P.x)<4?'  ·  ลิฟต์หลังเคาน์เตอร์':''))
 if($('where').textContent!==label)$('where').textContent=label
}
function interact(){
 if(!P.near||P.busy||P.jump>0||state!=="play")return
 stop();P.busy=true
 if(P.near==='lift'){
  const up=P.floor<3
  ride={from:P.floor,to:up?6:0,x:P.x,z:P.z,t:0}
  view.yaw=up?0:Math.PI;view.pitch=.17;P.face=up?Math.PI:0;animate(0)
 }else{
  const f=P.near;P.face=f.side*Math.PI/2;animate(3)
  setTimeout(()=>openViewer(f.entry),900)
 }
}
function openViewer(e) {
  stop();const art = $('v-art');art.classList.remove('big'); art.replaceChildren();
  if (e.image) { const i = new Image(); i.onerror=()=>art.textContent='เปิดรูปไม่ได้';i.src = e.image; i.alt = e.title; art.append(i); }
  else { const p = document.createElement('p'); p.textContent = '✦ ' + e.title; p.style.cssText = 'font-size:22px;font-weight:700;padding:40px 20px;text-align:center;margin:0'; art.append(p); }
  $('v-title').textContent = e.title; $('v-cat').textContent = e.category; $('v-weight').textContent = 'น้ำหนัก ' + e.weight;
  $('viewer').classList.remove('hidden'); $('v-close').focus();
}
function closeViewer() {
  $('viewer').classList.add('hidden'); P.busy = false; P.near = null; canvas.focus({ preventScroll: true });
}
$('v-close').onclick = closeViewer;
$('viewer').addEventListener('pointerdown', e => { if (e.target === $('viewer')) closeViewer(); });
$('act').onclick = interact;

addEventListener('keydown', e => {
  if (state !== 'play'||portrait()||$('settings').open) return;
  if (!$('viewer').classList.contains('hidden')) { if (e.code === 'Escape' || e.code === 'KeyE') closeViewer(); return; }
  if (e.repeat && ['Space','KeyE','Enter'].includes(e.code)) return; if (e.code === 'Space') { jumpReq = true; e.preventDefault(); }
  else if (e.code === 'KeyE' || e.code === 'Enter') interact();
  else { keys.add(e.code); if (e.code.startsWith('Arrow')) e.preventDefault(); }
});
addEventListener('keyup', e => keys.delete(e.code));
addEventListener('blur', () => keys.clear());

// camera look: drag on the canvas (any pointer) — joystick & buttons live above it
const looks = new Map();
canvas.addEventListener('pointerdown', e => { if (state !== 'play'||portrait()||$('settings').open) return; canvas.setPointerCapture(e.pointerId); looks.set(e.pointerId, [e.clientX, e.clientY]); });
canvas.addEventListener('pointermove', e => {
  const p = looks.get(e.pointerId); if (!p) return;
  if(looks.size===2){
   const q=[...looks.values()].find(v=>v!==p)
   view.dist=clamp(view.dist+(Math.hypot(p[0]-q[0],p[1]-q[1])-Math.hypot(e.clientX-q[0],e.clientY-q[1]))*.018,2,9)
   p[0]=e.clientX;p[1]=e.clientY;return
  }
  view.yaw -= (e.clientX - p[0]) * 0.006;
  view.pitch = clamp(view.pitch + (e.clientY - p[1]) * 0.005, -0.35, 1.05);
  p[0] = e.clientX; p[1] = e.clientY;
});
const endLook = e => looks.delete(e.pointerId);
canvas.addEventListener('pointerup', endLook); canvas.addEventListener('pointercancel', endLook);
canvas.addEventListener('wheel', e => { view.dist = clamp(view.dist + e.deltaY * 0.004, 2.6, 9); e.preventDefault(); }, { passive: false });
canvas.addEventListener('contextmenu', e => e.preventDefault());

// touch joystick + jump
{
  const base = $('joy'), knob = $('knob'); let id = null;
  const set = e => {
    const r = base.getBoundingClientRect(), R = r.width / 2;
    let dx = e.clientX - (r.left + R), dy = e.clientY - (r.top + R);
    const l = Math.hypot(dx, dy), m = Math.min(l, R);
    if (l > 0) { dx = dx / l * m; dy = dy / l * m; }
    knob.style.transform = `translate(${dx}px,${dy}px)`;
    joy.x = dx / R; joy.y = -dy / R; joy.on = m > 6;
  };
  base.addEventListener('pointerdown', e => { id = e.pointerId; base.setPointerCapture(id); set(e); e.preventDefault(); });
  base.addEventListener('pointermove', e => { if (e.pointerId === id) set(e); });
  const rel = e => { if (e.pointerId !== id) return; id = null; joy.on = false; joy.x = joy.y = 0; knob.style.transform = ''; };
  base.addEventListener('pointerup', rel); base.addEventListener('pointercancel', rel);
  const j = $('jump');
  j.addEventListener('pointerdown', e => { jumpReq = true; j.classList.add('on'); e.preventDefault(); });
  j.addEventListener('pointerup', () => j.classList.remove('on')); j.addEventListener('pointercancel', () => j.classList.remove('on'));
}

addEventListener('blur',stop);addEventListener('resize',stop)
$('v-art').onclick=()=>$('v-art').classList.toggle('big')
$('pages').onclick=()=>{if(!P.busy){P.near=null;page=(page+1)%Math.ceil(ENTRIES.length/12);showPage()}}
$('options').onclick=()=>{if(!P.busy){stop();$('settings').showModal()}}
$('resume').onclick=()=>$('settings').close()
$('settings').onclose=stop
$('photo').onclick=()=>{draw(true);const a=document.createElement('a');a.download='suu-museum.png';a.href=canvas.toDataURL();a.click()}
async function fullscreen(){
 try{if(!document.fullscreenElement)await document.documentElement.requestFullscreen({navigationUI:'hide'})}catch{}
 try{await screen.orientation.lock('landscape')}catch{}
}
$('full').onclick=()=>document.fullscreenElement?document.exitFullscreen():fullscreen()
$('turn').onclick=fullscreen
document.addEventListener('fullscreenchange',()=>{$('full').textContent=document.fullscreenElement?'ออกเต็มจอ':'⛶ เต็มจอ'})
$('swap').onclick=()=>{if(P.busy)return;stop();state='boot';$('boot').classList.remove('hidden');$('hud').classList.add('hidden')}
$('start').onclick=()=>{
 fullscreen();selectModel();state='play';P.clip=P.t=0
 try{localStorage.setItem('suu_char',chosen)}catch{}
 $('boot').classList.add('hidden');$('hud').classList.remove('hidden');canvas.focus()
 setTimeout(()=>$('keys').classList.add('hidden'),8500)
}
let last=0,previewTime=0
function frame(now){
 const dt=clamp((now-last)/1000,0,.05);last=now
 if(!portrait()&&!document.hidden&&canvas.clientWidth!==0){
  if(state==='play'){
   if(!$('settings').open&&$('viewer').classList.contains('hidden'))update(dt)
   draw()
  }else if(now-previewTime>60){
   thumb($('preview'),cast[chosen],Math.sin(now/1200)*.55,now/2800%1);previewTime=now
  }
 }
 requestAnimationFrame(frame)
}
function thumb(c,m,angle,t){
 const n=c.width,g=c.getContext('2d'),tmp=document.createElement('canvas')
 tmp.width=tmp.height=n
 g.clearRect(0,0,n,n);g.save();g.scale(n,n)
 for(const [y,col] of [[.863,'#d0d6da'],[.82,'white']]){
  g.beginPath();g.ellipse(.5,y,.32,.067,0,0,7);g.fillStyle=col;g.fill()
 }
 g.restore()
 tmp.getContext('2d').putImageData(new ImageData(raster(m,n,0,t,angle,.16,1,1.06),n,n),0,0);g.drawImage(tmp,0,0)
}
async function load(file){
 const r=await fetch('/assets/walk/'+file)
 if(!r.ok)throw Error(file+' '+r.status)
 return r.arrayBuffer()
}
async function boot(){
 try{const n=localStorage.getItem('suu_char');if(CHARS.includes(n))chosen=n}catch{}
 const data=await load('pavilion.bin')
 for(const m of meshes){
  m.pos=new Float32Array(data,...m.pos);m.normal=new Float32Array(data,...m.normal);m.indices=new (m.wide?Uint32Array:Uint16Array)(data,...m.indices)
 }
 meshes.push(...buildPark());furnish()
 meshes.sort((a,b)=>Number(a.mat==='glass')-Number(b.mat==='glass'))
 setupGPU()
 for(const {m} of frames){m.tex=gl.createTexture();attribute(m,2,new Float32Array([0,0,1,0,1,1,0,1]),2,gl.FLOAT)}
 showPage()
 avatar={};meshes.splice(meshes.findIndex(m=>m.mat==='glass'),0,avatar)
 for(let i=0;i<CHARS.length;i+=4){
  await Promise.all(CHARS.slice(i,i+4).map(async n=>{cast[n]=decode(await load('cast/'+n+'.glb'))}))
  $('bar-fill').style.width=((i+4)/12*100)+'%';$('boot-msg').textContent='กำลังโหลดตัวละคร '+(i+4)+' / 12'
 }
 for(const n of CHARS){
  const b=document.createElement('button'),c=document.createElement('canvas');c.width=c.height=140
  thumb(c,cast[n],.18,0);b.append(c,n);b.setAttribute('aria-pressed',String(n===chosen))
  b.onclick=()=>{chosen=n;for(const a of $('picker').children)a.setAttribute('aria-pressed',String(a===b))}
  $('picker').append(b)
 }
 selectModel();draw()
 if(gl.getError())throw Error('WebGL • โปรดตรวจสอบการเรนเดอร์')
 $('bar').hidden=true;$('boot-msg').textContent='เลือกตัวละคร  ·  '+(OWNER||'suu')
 $('picker').classList.remove('hidden');$('start').classList.remove('hidden')
 requestAnimationFrame(frame)
}
canvas.addEventListener('webglcontextlost',e=>{e.preventDefault();$('boot').classList.remove('hidden');$('boot-msg').textContent='การแสดงผลหยุดชั่วคราว'})
canvas.addEventListener('webglcontextrestored',()=>location.reload())
boot().catch(err=>{console.error(err);$('boot-msg').textContent='โหลดไม่สำเร็จ • '+err.message;const b=document.createElement('button');b.textContent='ลองอีกครั้ง';b.onclick=()=>location.reload();$('boot-msg').append(b)})
