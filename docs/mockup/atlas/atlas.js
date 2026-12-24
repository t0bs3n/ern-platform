'use strict';
// Atlas of esports research, Esports Research Network. Needs d3 (d3.min.js) and three data files: meta.json, works.json, links.json.
{
const $=i=>document.getElementById(i),esc=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const nf=n=>n.toLocaleString('en-GB'),norm=s=>s.normalize('NFKD').replace(/[\u0300-\u036f]/g,'').toLowerCase(),slug=s=>norm(s).replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'');
const calm=matchMedia('(prefers-reduced-motion:reduce)').matches,D=calm?0:650,Y0=2000,Y1=2026;
const works=n=>nf(n)+(n===1?' work':' works');
// fields of one work in works.json
const TI=0,YR=1,AU=2,VE=3,UR=4,CI=5,TY=6,OK=7,OA=8,TP=9,TE=10,ME=11,CO=12,PE=13;
const MS=['Surveys','Interviews and ethnography','Concepts and law','Experiments','Machine learning','Reviews','Systems and design'];
const MQ=['with surveys','with interviews or ethnography','through concepts or law','with experiments','with machine learning','in a review','by building a system'];
const VIEWS=[['topics','What is studied?','Topics, themes, single works'],['people','Who studies it?','People and their co-authors'],['world','Where?','Countries and partners'],['gaps','What is missing?','Combinations few have studied']];
const ICON={'topics': '<circle cx="8" cy="9" r="5"/><circle cx="17" cy="15" r="4"/><circle cx="17" cy="5.5" r="2"/>', 'people': '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-4 3-6 6.5-6s6.5 2 6.5 6M16 5a3.5 3.5 0 0 1 0 6.500M18 14.500c2.200.8 3.500 2.700 3.500 5.500"/>', 'world': '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/>', 'gaps': '<path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/><path d="M14 14h6v6h-6z" stroke-dasharray="2.500 2.500"/>'};
const FULL={topic:-1,term:-1,method:-1,country:-1,person:-1,topic2:-1,q:'',y0:Y0,y1:Y1,strict:false,work:-1};
const S={view:'topics',...FULL,sort:'c',shown:8,gap:'m'};
let M,W,L=null,hay,hit=[],base=[],on;

async function load(){
  const get=async(u,cb)=>{const r=await fetch(u);if(!r.ok)throw Error(u+' '+r.status);if(!r.body)return r.json();const rd=r.body.getReader(),p=[];let n=0;for(;;){const{done,value}=await rd.read();if(done)break;p.push(value);n+=value.length;cb?.(n)}return JSON.parse(await new Blob(p).text())};
  [M,W]=await Promise.all([get('data/meta.json'),get('data/works.json',n=>{$('pb').style.width=Math.min(100,n/31000)+'%';$('pt').textContent=(n/1e6).toFixed(1)+' MB received'})]);
  M.countries.forEach(c=>c[1]={KR:'South Korea',GB:'United Kingdom',NL:'Netherlands',TR:'Türkiye',KP:'North Korea',US:'United States'}[c[0]]||c[1]);
  hay=W.map(w=>norm([w[TI],w[AU],w[VE],w[PE].map(p=>M.people[p][0]).join(' '),w[TE].map(t=>M.terms[t][0]).join(' ')].join(' ')));
  on=new Uint8Array(W.length);$('load').remove();
  get('data/links.json').then(l=>{L=l;if(S.work>=0){panel();if(S.view==='topics')scene()}});
}
// ---------- filters ----------
const test=(i,skip)=>{const w=W[i];
  if(!(S.y0<=Y0&&S.y1>=Y1)&&!(w[YR]&&(w[YR]>=S.y0||S.y0<=Y0)&&w[YR]<=S.y1))return false;
  if(S.strict&&!w[OK])return false;if(skip==='all')return true;
  if(S.method>=0&&w[ME]!==S.method)return false;if(S.topic2>=0&&!w[TP].includes(S.topic2))return false;
  if(skip!=='country'&&S.country>=0&&!w[CO].includes(S.country))return false;
  if(skip!=='person'&&S.person>=0&&!w[PE].includes(S.person))return false;
  if(skip!=='topic'){if(S.topic>=0&&!w[TP].includes(S.topic))return false;if(S.term>=0&&!w[TE].includes(S.term))return false}
  return !S.qq||S.qq.every(k=>hay[i].includes(k))};
const pick=skip=>{const o=[];for(let i=0;i<W.length;i++)if(test(i,skip))o.push(i);return o};
const tally=(l,k)=>{const c=new Map;for(const i of l)for(const v of W[i][k])c.set(v,(c.get(v)||0)+1);return c};
const top=(c,n)=>[...c].sort((a,b)=>b[1]-a[1]).slice(0,n);
const set=(o,keep)=>{if(!keep)S.work=-1;Object.assign(S,o);S.shown=8;update()};
const free=()=>S.topic<0&&S.term<0&&S.method<0&&S.country<0&&S.person<0&&S.topic2<0&&!S.q;
function update(){S.qq=S.q?norm(S.q).split(/[\s,]+/).filter(Boolean):null;hit=pick();base=pick('all');on.fill(0);for(const i of hit)on[i]=1;
  tabs();chips();scene();years();panel();hash()}
function tabs(){$('tabs').innerHTML=VIEWS.map(([k,n,d])=>`<button data-v="${k}" aria-pressed="${k===S.view}"><i><svg viewBox="0 0 24 24" aria-hidden="true">${ICON[k]}</svg></i><span><b>${n}</b><small>${d}</small></span></button>`).join('')}
$('tabs').onclick=e=>{const v=e.target.closest('button')?.dataset.v;if(v)set({view:v})};
const label={topic:v=>M.topics[v][1],term:v=>M.terms[v][0],method:v=>MS[v],topic2:v=>M.topics[v][1],country:v=>M.countries[v][1],person:v=>M.people[v][0]};
function chips(){let h='';for(const k in label)if(S[k]>=0&&!(S.view==='topics'&&(k==='topic'||k==='term')))h+=`<button data-k="${k}" aria-label="Remove ${esc(label[k](S[k]))}">${esc(label[k](S[k]))}</button>`;
  if(S.q)h+=`<button data-k="q">“${esc(S.q)}”</button>`;if(S.y0>Y0||S.y1<Y1)h+=`<button data-k="y">${S.y0===S.y1?S.y0:S.y0+' to '+S.y1}</button>`;
  if((h.match(/<button/g)||[]).length>1)h+='<button class="all" data-k="all">Clear all</button>';$('chips').innerHTML=h||'<span>No filters set. Whatever you click narrows the atlas, and the filter stays when you change the question.</span>'}
$('chips').onclick=e=>{const k=e.target.closest('button')?.dataset.k;if(!k)return;stop();if(k==='all')set({...FULL,strict:S.strict});else if(k==='y')set({y0:Y0,y1:Y1});else if(k==='q')set({q:''});else if(k==='topic')set({topic:-1,term:-1});else set({[k]:-1})};
// ---------- tooltip ----------
const T=$('tip'),tip=(e,h)=>{T.innerHTML=h;T.style.opacity=1;const r=T.getBoundingClientRect();T.style.left=Math.max(8,Math.min(innerWidth-r.width-8,e.clientX+14))+'px';T.style.top=(e.clientY+18+r.height>innerHeight?e.clientY-r.height-12:e.clientY+18)+'px'},untip=()=>T.style.opacity=0;
// ---------- scenes ----------
const svg=d3.select('#svg'),css=v=>getComputedStyle(document.documentElement).getPropertyValue(v).trim();
let root,zoomer=null,cw=0,ch=0,kind='',lo,hi,col,onHi,ink;
const hush=s=>s.interrupt().selectAll('*').interrupt();
function fresh(k){if(kind===k&&root)return false;hush(svg);svg.selectAll('*').remove();svg.on('.zoom',null);svg.node().__zoom=d3.zoomIdentity;zoomer=null;kind=k;root=svg.append('g');return true}
const shade=v=>col(Math.max(0,Math.min(1,v))),lum=c=>{const r=d3.rgb(c);return(.2126*(r.r/255)**2.2+.7152*(r.g/255)**2.2+.0722*(r.b/255)**2.2)},txt=c=>lum(c)>.24?'#21242c':'#fff';
// how new a set of works is: share since 2023
const young=l=>l.length?l.filter(i=>W[i][YR]>=2023).length/l.length:0,ageC=l=>shade((young(l)-.25)/.6);
function lines(s,r,f){const wd=s.split(' '),max=Math.max(6,r*1.72/(f*.56)),o=[''];for(const w of wd){const c=o[o.length-1];if((c+' '+w).trim().length<=max)o[o.length-1]=(c+' '+w).trim();else o.push(w)}return o.filter(Boolean)}
function write(g,s,sub,r,color,below){g.selectAll('text').remove();let f=Math.max(12,Math.min(20,r/4.1));const long=Math.max(...s.split(' ').map(w=>w.length));if(long*f*.58>r*1.86)f=r*1.86/long/.58;const l=lines(s,r,f);if(f<9||l.length*f*1.12+f>r*1.9){if(!below||r>16)return;const up=below>ch-60?-1:1,t=g.append('text').attr('text-anchor','middle').attr('fill',css('--ink')).style('font-size','12px'),q=s.split(' ').length>2?s.split(/ (?=and )/):[s],y0=up>0?r+14:-r-6-q.length*14;q.forEach((x,i)=>t.append('tspan').attr('x',0).attr('y',y0+i*14).text(x));t.append('tspan').attr('x',0).attr('y',y0+q.length*14).style('font-weight',400).text(sub);return}const t=g.append('text').attr('text-anchor','middle').attr('fill',color).style('font-size',f+'px');
  l.forEach((x,i)=>t.append('tspan').attr('x',0).attr('y',(i-(l.length-1)/2-(sub?.35:0))*f*1.12+f*.35).text(x));if(sub)t.append('tspan').attr('x',0).attr('y',((l.length+1)/2-.35)*f*1.12+f*.35).style('font-weight',400).text(sub)}
function scene(){const st=$('stage');st.dataset.view=S.view;cw=st.clientWidth;ch=st.clientHeight;svg.attr('viewBox',`0 0 ${cw} ${ch}`);col=d3.interpolateLab(css('--lo'),css('--hi'));
  $('gaps').hidden=S.view!=='gaps';$('svg').style.display=S.view==='gaps'?'none':'';$('zoom').hidden=!(S.view==='people'||S.view==='world');untip();
  ({topics:S.topic<0?sTopics:S.term<0?sTerms:sWorks,people:sPeople,world:sWorld,gaps:sGaps})[S.view]()}
const key=h=>$('key').innerHTML=h,crumb=(h,t)=>{$('crumb').innerHTML=h;$('hint').textContent=t};
const dark=()=>lum(css('--hi'))>lum(css('--lo')),ageKey=()=>`<span>Newer research <i></i> ${dark()?'brighter':'darker'} = more of it since 2023</span>`;
$('crumb').onclick=e=>{const b=e.target.closest('button');if(!b)return;set(b.dataset.b==='all'?{topic:-1,term:-1}:{term:-1})};
// shared circle drawing: pale ring = everything in these years, filled disc = what matches the filters
function bubbles(data,from,click,hover){const filt=data.some(d=>d.l.length!==d.n),g=root.selectAll('g.b').data(data,d=>d.id);
  g.exit().remove();
  const en=g.enter().append('g').attr('class','b').attr('tabindex',0).attr('role','button').attr('transform',d=>`translate(${from?from[0]:d.x},${from?from[1]:d.y})`);
  en.append('circle').attr('class','o').attr('r',0);en.append('circle').attr('class','f').attr('r',0).style('pointer-events','none');en.append('g').attr('class','t').attr('opacity',0);
  const a=en.merge(g).attr('aria-label',d=>`${d.name}, ${works(d.l.length)}`).on('click',(e,d)=>click(d,e)).on('keydown',(e,d)=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();click(d,e)}}).on('pointermove',(e,d)=>{if(e.pointerType==='mouse')tip(e,`<b>${esc(d.name)}</b><small>${d.l.length!==d.n?nf(d.l.length)+' of '+works(d.n)+' match':works(d.n)}, ${Math.round(young(d.l.length?d.l:[])*100)}% since 2023${d.more?'<br>'+esc(d.more):''}</small>`);hover?.(d)}).on('pointerleave',()=>{untip();hover?.(null)});
  a.transition().duration(D).attr('transform',d=>`translate(${d.x},${d.y})`);
  a.select('.o').attr('stroke',css('--ring')).transition().duration(D).attr('r',d=>d.r).attr('fill',css('--ring'));
  a.select('.f').attr('stroke',css('--edge')).transition().duration(D).attr('r',d=>d.l.length?Math.max(2.5,filt?d.r*Math.sqrt(d.l.length/d.n):d.r):0).attr('fill',d=>ageC(d.l));
  a.each(function(d){const fr=filt?d.r*Math.sqrt(d.l.length/Math.max(1,d.n)):d.r;write(d3.select(this).select('.t'),d.name,nf(d.l.length),d.r,fr>d.r*.72?txt(ageC(d.l)):css('--ink'),kind==='topics'&&d.y)});
  a.select('.t').transition().delay(from?D*.5:0).duration(D/2).attr('opacity',1);return filt}
const layout=()=>M.layout[cw<620?1:0];
function place(i){const l=layout(),k=Math.min(cw/l.w,ch/l.h),dx=(cw-l.w*Math.min(cw/l.w,k*1.25))/2;const kx=Math.min(cw/l.w,k*1.25),p=l.p[i];return[dx+p[0]*kx,(ch-l.h*k)/2+p[1]*k,p[2]*k]}
let nTot;
function sTopics(){const nu=fresh('topics');if(nu)root.append('g').attr('class','rel');
  const all=M.topics.map(()=>[]),m=M.topics.map(()=>[]);for(const i of base)for(const t of W[i][TP])all[t].push(i);for(const i of hit)for(const t of W[i][TP])m[t].push(i);
  nTot||=M.topics.map((_,t)=>W.filter(w=>w[TP].includes(t)).length);
  const data=M.topics.map((t,i)=>{const[x,y,r]=place(i);return{id:i,name:t[1],more:t[2],x,y,r:Math.max(3,r*Math.sqrt(all[i].length/nTot[i])),n:all[i].length,l:m[i]}});
  const rel=d=>{const g=root.select('.rel');if(!d){g.selectAll('*').remove();return}const l=M.rel.filter(r=>r[0]===d.id||r[1]===d.id).sort((a,b)=>b[2]-a[2]).slice(0,4);g.selectAll('path').data(l,r=>r[0]+'-'+r[1]).join('path').attr('d',r=>{const a=data[r[0]],b=data[r[1]];return`M${a.x},${a.y}L${b.x},${b.y}`}).attr('stroke',css('--sel')).attr('stroke-width',r=>2+r[2]*22).attr('stroke-opacity',.55).attr('fill','none')};
  const filt=bubbles(data,nu?[cw/2,ch/2]:null,d=>{zoomFrom=[d.x,d.y];set({topic:d.id,term:-1})},rel);
  crumb('All topics',cw<620?'Tap a circle to go inside.':'Each circle is a topic, sized by its number of works. Neighbours are related. Click a circle to go inside.');
  key((filt?`<span><b style="background:${css('--ring')}"></b>all works</span><span><b style="background:${css('--mark')}"></b>works that match your filters</span>`:'')+ageKey())}
let zoomFrom=null;
const topicWorks=()=>pick('topic').filter(i=>W[i][TP].includes(S.topic));
// circles pushed apart until they fill the whole stage without overlap
function packed(data,pad){const tot=d3.sum(data,d=>d.v),big=Math.sqrt(d3.max(data,d=>d.v));let out;
  for(let fill=data.length<4?.34:.64;fill>.2;fill-=.05){const k=Math.min(Math.sqrt(fill*cw*ch/(Math.PI*tot)),(ch/2-10)*.62/big),ns=data.map((d,i)=>{const a=i*2.4,q=Math.sqrt((i+.5)/data.length)*.46;return{...d,r:Math.sqrt(d.v)*k,x:cw/2+Math.cos(a)*q*cw,y:ch/2+Math.sin(a)*q*ch}});
    const sim=d3.forceSimulation(ns).force('x',d3.forceX(cw/2).strength(.035*ch/cw)).force('y',d3.forceY(ch/2).strength(.035*Math.min(2,cw/ch))).force('c',d3.forceCollide(d=>d.r+pad/2).iterations(3)).stop();
    for(let t=0,n=data.length>120?110:260;t<n;t++){sim.tick();for(const p of ns){p.x=Math.max(p.r+6,Math.min(cw-p.r-6,p.x));p.y=Math.max(p.r+6,Math.min(ch-p.r-6,p.y))}}
    out=ns;const qt=d3.quadtree(ns,d=>d.x,d=>d.y),mr=d3.max(ns,d=>d.r);let bad=0;for(const p of ns)qt.visit((n,x0,y0,x1,y1)=>{if(!n.length){const o=n.data;if(o!==p&&Math.hypot(o.x-p.x,o.y-p.y)<o.r+p.r-1.5)bad++}return x0>p.x+p.r+mr||x1<p.x-p.r-mr||y0>p.y+p.r+mr||y1<p.y-p.r-mr});if(bad<=data.length*.02)break}
  return out}
function sTerms(){const nu=fresh('terms'+S.topic),t=S.topic,a=base.filter(i=>W[i][TP].includes(t)),m=new Set(topicWorks()),by=new Map;
  for(const i of a)for(const k of W[i][TE]){if(!by.has(k))by.set(k,[]);by.get(k).push(i)}
  const li=[...by].sort((p,q)=>(q[1].length*(M.terms[q[0]][1]===t?1.6:1))-(p[1].length*(M.terms[p[0]][1]===t?1.6:1))).slice(0,cw<620?14:22);
  const data=packed(li.map(([k,l])=>({id:k,name:M.terms[k][0],n:l.length,v:l.length,l:l.filter(i=>m.has(i))})),2);
  const filt=bubbles(data,nu?(zoomFrom||[cw/2,ch/2]):null,d=>{zoomFrom=[d.x,d.y];set({term:d.id})});
  crumb(`<button data-b="all">All topics</button> › ${esc(M.topics[t][1])}`,'What this topic is made of. Click a circle to see the single works. A work can be in several circles.');
  key((filt?`<span><b style="background:${css('--ring')}"></b>all works</span><span><b style="background:${css('--mark')}"></b>works that match your filters</span>`:'')+ageKey())}
function sWorks(){const id=`works${S.topic}-${S.term}`,nu=fresh(id);let l=hit.filter(i=>W[i][TE].includes(S.term)).sort((a,b)=>W[b][CI]-W[a][CI]);const tot=l.length;l=l.slice(0,450);if(S.work>=0&&!l.includes(S.work))l.push(S.work);
  if(nu)root.append('g').attr('class','ln');
  const data=l.length?packed(l.map(i=>({id:i,v:14+Math.sqrt(W[i][CI])*3.2+(l.length<40?14:0)})),l.length>150?1:2):[];for(const n of data)n.r=Math.min(n.r,60);
  const pos=new Map(data.map(d=>[d.id,d])),nb=new Set;if(S.work>=0&&L){for(const j of L[S.work][0])if(pos.has(j))nb.add(j);for(const d of data)if(L[d.id][0].includes(S.work))nb.add(d.id)}
  const me=pos.get(S.work);root.select('.ln').selectAll('path').data(me?data.filter(d=>nb.has(d.id)):[],d=>d.id).join('path').attr('d',d=>`M${me.x},${me.y}L${d.x},${d.y}`).attr('stroke',css('--sel')).attr('stroke-width',1.6).attr('stroke-opacity',.6);
  const g=root.selectAll('circle.b').data(data,d=>d.id);g.exit().remove();
  g.enter().append('circle').attr('class','b').attr('cx',zoomFrom?.[0]??cw/2).attr('cy',zoomFrom?.[1]??ch/2).attr('r',0).attr('tabindex',0).attr('role','button').merge(g).attr('aria-label',d=>W[d.id][TI]).on('click',(e,d)=>open(d.id)).on('keydown',(e,d)=>{if(e.key==='Enter')open(d.id)}).on('pointermove',(e,d)=>{if(e.pointerType==='mouse')tip(e,workTip(d.id))}).on('pointerleave',untip)
   .attr('stroke',d=>d.id===S.work?css('--sel'):css('--edge')).attr('stroke-width',d=>d.id===S.work?4:1)
   .transition().duration(D).attr('cx',d=>d.x).attr('cy',d=>d.y).attr('r',d=>d.r).attr('fill',d=>shade(((W[d.id][YR]||2016)-2010)/16)).attr('fill-opacity',d=>me&&d.id!==S.work&&!nb.has(d.id)?.28:1);
  if(nu)root.append('g').attr('class','lb').attr('opacity',0).transition().delay(D*.6).duration(D/2).attr('opacity',1);
  root.select('.lb').raise().selectAll('text').data(data.filter(d=>d.r>=25&&W[d.id][AU]),d=>d.id).join('text').attr('text-anchor','middle').attr('fill',d=>me&&d.id!==S.work&&!nb.has(d.id)?css('--ink'):txt(shade(((W[d.id][YR]||2016)-2010)/16))).each(function(d){const n=W[d.id][AU].replace(/ (et al\.|and .*)$/,''),f=Math.min(14,d.r*1.8/Math.max(4,n.length)/.56),t=d3.select(this);t.selectAll('*').remove();t.append('tspan').attr('x',d.x).attr('y',d.y).style('font-weight',600).style('font-size',f+'px').text(f>=10?n:'');t.append('tspan').attr('x',d.x).attr('y',d.y+(f>=10?14:4)).style('font-size','12px').text(W[d.id][YR]||'')});
  crumb(`<button data-b="all">All topics</button> › <button data-b="topic">${esc(M.topics[S.topic][1])}</button> › ${esc(M.terms[S.term][0])}`,me?(nb.size?`${nb.size} linked works here cite it or are cited by it.`:'No citation link to another work in this circle.'):`Each circle is one work${tot>450?`, the 450 most cited of ${nf(tot)}`:''}. Bigger means more citations. Click one to follow its links.`);
  key(`<span>2010 <i></i> 2026, ${dark()?'brighter':'darker'} = newer</span>`)}
const workTip=i=>`<b>${esc(W[i][TI])}</b><small>${esc([W[i][AU],W[i][YR]||'no year'].filter(Boolean).join(', '))}</small>`;
const open=i=>{set({work:i},true)};
// people
function withZoom(ext){zoomer=d3.zoom().scaleExtent(ext).filter(e=>e.type==='wheel'?e.ctrlKey||e.metaKey:e.type==='touchstart'?e.touches.length>1||d3.zoomTransform(svg.node()).k>1.01:!e.button).on('zoom',e=>{root.attr('transform',e.transform);rescale(e.transform.k)});svg.call(zoomer).on('dblclick.zoom',null)}
let rescale=()=>{};
const zb=k=>zoomer&&svg.transition().duration(D/2).call(zoomer.scaleBy,k);$('zi').onclick=()=>zb(1.7);$('zo').onclick=()=>zb(1/1.7);$('zr').onclick=()=>zoomer&&svg.transition().duration(D).call(zoomer.transform,d3.zoomIdentity);
let pin=null;
function sPeople(){const nu=fresh('people'+cw),ids=pin?.ids||M.people.map((_,i)=>i).filter(i=>M.people[i].length>2);
  if(!pin||pin.cw!==cw||pin.ch!==ch){const xs=d3.extent(ids,i=>M.people[i][2]),ys=d3.extent(ids,i=>M.people[i][3]),kx=(cw-40)/(xs[1]-xs[0]),ky=(ch-40)/(ys[1]-ys[0]);pin={ids,cw,ch,has:new Set(ids),k:Math.min(kx,ky),p:new Map(ids.map(i=>[i,[cw/2+(M.people[i][2]-(xs[0]+xs[1])/2)*Math.min(kx,ky*1.5),ch/2+(M.people[i][3]-(ys[0]+ys[1])/2)*Math.min(ky,kx*1.5)]]))}}
  const P=pin.p,l=pick('person'),c=tally(l,PE),all=tally(base,PE),sel=S.person,near=new Set;if(sel>=0)for(const[a,b]of M.links){if(a===sel)near.add(b);if(b===sel)near.add(a)}
  if(nu){withZoom([1,12]);root.append('g').attr('class','ln');root.append('g').attr('class','nd');root.append('g').attr('class','lb')}
  const R=i=>c.get(i)?1.5+1.3*Math.sqrt(c.get(i))*Math.min(1.2,cw/900+.35):1.6,filt=l.length!==base.length;
  root.select('.ln').selectAll('path').data(M.links.filter(e=>P.has(e[0])&&P.has(e[1]))).join('path').attr('d',e=>`M${P.get(e[0])}L${P.get(e[1])}`).attr('stroke',e=>sel>=0&&(e[0]===sel||e[1]===sel)?css('--sel'):css('--grey')).attr('stroke-opacity',e=>sel>=0?(e[0]===sel||e[1]===sel?.9:.18):c.get(e[0])&&c.get(e[1])?.95:.12).attr('vector-effect','non-scaling-stroke').attr('stroke-width',e=>Math.min(5,.7+e[2]*.35));
  const nd=root.select('.nd').selectAll('circle').data([...P.keys()],d=>d).join('circle').attr('class','b').attr('cx',i=>P.get(i)[0]).attr('cy',i=>P.get(i)[1]).attr('fill',i=>i===sel?css('--sel'):c.get(i)?css('--mark'):css('--grey')).attr('fill-opacity',i=>sel>=0&&i!==sel&&!near.has(i)?.25:c.get(i)?(sel>=0?.92:.72):.5).on('click',(e,i)=>set({person:i===sel?-1:i})).on('pointermove',(e,i)=>{if(e.pointerType==='mouse')tip(e,`<b>${esc(M.people[i][0])}</b><small>${esc(M.people[i][1])}<br>${filt?`${c.get(i)||0} of ${works(all.get(i)||0)} match`:works(c.get(i)||0)}</small>`)}).on('pointerleave',untip);
  const rank=[...P.keys()].filter(i=>c.get(i)).sort((a,b)=>(b===sel)-(a===sel)||near.has(b)-near.has(a)||c.get(b)-c.get(a));
  rescale=k=>{const s=1/Math.sqrt(k);nd.attr('r',i=>R(i)*s);const f=13/k,box=[],show=[];for(const i of rank){if(show.length>(sel>=0?60:cw/34+k*14))break;const[x,y]=P.get(i),wd=M.people[i][0].length*f*.56,r=R(i)*s,b=[x-wd/2,y-r-f*1.25,x+wd/2,y-r-f*.1];if(sel>=0&&i!==sel&&!near.has(i))break;if(b[0]<(k===1?4:-1e4)&&k===1)continue;if(b[2]>cw-4&&k===1)continue;if(box.some(q=>b[0]<q[2]&&b[2]>q[0]&&b[1]<q[3]&&b[3]>q[1]))continue;box.push(b);show.push([i,x,y-r-f*.3])}
   root.select('.lb').selectAll('text').data(show,d=>d[0]).join('text').attr('x',d=>d[1]).attr('y',d=>d[2]).attr('text-anchor','middle').attr('fill',css('--ink')).attr('stroke',css('--lav')).attr('stroke-width',3.5/k).attr('paint-order','stroke').style('font-size',f+'px').style('font-weight',600).text(d=>M.people[d[0]][0])};
  rescale(d3.zoomTransform(svg.node()).k);
  if(sel!==sPeople.at||nu){sPeople.at=sel;let t=d3.zoomIdentity;if(sel>=0&&P.has(sel)){const q=[sel,...near].filter(i=>P.has(i)).map(i=>P.get(i)),a=d3.extent(q,z=>z[0]),b=d3.extent(q,z=>z[1]),z=Math.min(5,(cw-150)/(a[1]-a[0]+60),(ch-110)/(b[1]-b[0]+40));t=d3.zoomIdentity.translate(cw/2,ch/2).scale(Math.max(1,z)).translate(-(a[0]+a[1])/2,-(b[0]+b[1])/2)}svg.transition().duration(D).call(zoomer.transform,t)}
  crumb(sel>=0?esc(M.people[sel][0]):'People and who they write with',sel>=0?(near.size?`Lines lead to ${near.size} co-authors in the atlas.`:'No co-author with three or more works in the atlas.'):'A dot is a person with at least four works, a line means they published together. Click someone.');
  key(`<span><b style="background:${css('--mark')}"></b>bigger = more works${filt?' that match your filters':''}</span><span>Zoom with the buttons, two fingers, or Ctrl and the wheel</span>`)}
// world
function sWorld(){const nu=fresh('world'+cw),k=Math.min(cw/1000,ch/530),ox=(cw-1000*k)/2,oy=(ch-530*k)/2,l=pick('country'),c=tally(l,CO),all=tally(base,CO),sel=S.country;
  if(nu){withZoom([1,14]);root.append('g').attr('class','land').attr('transform',`translate(${ox},${oy}) scale(${k})`).selectAll('path').data(Object.entries(M.world)).join('path').attr('d',d=>d[1]).attr('fill',css('--land')).attr('stroke',css('--lav')).attr('stroke-width',.8);root.append('g').attr('class','ln');root.append('g').attr('class','nd');root.append('g').attr('class','lb')}
  const xy=i=>[ox+M.countries[i][2]*k,oy+M.countries[i][3]*k],mx=Math.max(1,...c.values()),R=i=>Math.max(2.5,Math.sqrt((c.get(i)||0)/mx)*(cw<620?24:36)),filt=l.length!==base.length;
  const ids=[...all.keys()].filter(i=>M.countries[i][2]>-50).sort((a,b)=>(c.get(b)||0)-(c.get(a)||0)),part=new Map;
  if(sel>=0)for(const i of hit)for(const j of W[i][CO])if(j!==sel)part.set(j,(part.get(j)||0)+1);
  root.select('.ln').selectAll('path').data(sel>=0?[...part].filter(p=>M.countries[p[0]][2]>-50):[],d=>d[0]).join('path').attr('d',d=>{const a=xy(sel),b=xy(d[0]),m=[(a[0]+b[0])/2,(a[1]+b[1])/2-Math.hypot(a[0]-b[0],a[1]-b[1])*.22];return`M${a}Q${m} ${b}`}).attr('fill','none').attr('stroke',css('--sel')).attr('stroke-opacity',.75).attr('stroke-width',d=>1+Math.sqrt(d[1])).attr('vector-effect','non-scaling-stroke');
  const nd=root.select('.nd').selectAll('circle').data(ids,d=>d).join('circle').attr('class','b').attr('tabindex',0).attr('role','button').attr('aria-label',i=>`${M.countries[i][1]}, ${works(c.get(i)||0)}`).attr('cx',i=>xy(i)[0]).attr('cy',i=>xy(i)[1]).attr('fill',i=>i===sel?css('--sel'):c.get(i)?css('--mark'):css('--grey')).attr('fill-opacity',i=>sel>=0&&i!==sel&&!part.has(i)?.25:.82).attr('stroke',css('--lav')).attr('stroke-width',1.5).attr('vector-effect','non-scaling-stroke').on('click',(e,i)=>set({country:i===sel?-1:i})).on('keydown',(e,i)=>{if(e.key==='Enter')set({country:i===sel?-1:i})}).on('pointermove',(e,i)=>{if(e.pointerType==='mouse')tip(e,`<b>${esc(M.countries[i][1])}</b><small>${works(c.get(i)||0)}${filt?' match':''}${part.has(i)?`<br>${part.get(i)} together with ${esc(M.countries[sel][1])}`:''}</small>`)}).on('pointerleave',untip);
  rescale=z=>{const s=1/Math.pow(z,.7);nd.attr('r',i=>R(i)*s);const f=13/z,box=[],show=[];for(const i of sel>=0?[sel,...ids.filter(x=>x!==sel)]:ids){if(!c.get(i)||show.length>12+z*10)break;if(sel>=0&&i!==sel&&!part.has(i))continue;const[x,y]=xy(i),t=M.countries[i][1],wd=t.length*f*.58,b=[x-wd/2,y-f*.7,x+wd/2,y+f*.7];if(z===1&&(b[0]<4||b[2]>cw-4))continue;const r=R(i)*s;if(wd>r*2){b[1]+=r+f*.8;b[3]+=r+f*.8}if(box.some(q=>b[0]<q[2]&&b[2]>q[0]&&b[1]<q[3]&&b[3]>q[1]))continue;box.push(b);show.push([i,x,(b[1]+b[3])/2+f*.35,wd<=r*2])}
   root.select('.lb').selectAll('text').data(show,d=>d[0]).join('text').attr('x',d=>d[1]).attr('y',d=>d[2]).attr('text-anchor','middle').attr('fill',d=>d[3]?txt(d[0]===sel?css('--sel'):css('--mark')):css('--ink')).attr('stroke',d=>d[3]?'none':css('--lav')).attr('stroke-width',3/z).attr('paint-order','stroke').style('font-size',f+'px').style('font-weight',600).text(d=>M.countries[d[0]][1])};
  rescale(d3.zoomTransform(svg.node()).k);
  crumb(sel>=0?esc(M.countries[sel][1]):'Where the authors work',sel>=0?(part.size?`Lines show the ${part.size} countries it publishes with.`:'No joint work with another country yet.'):'The circle grows with the number of works. Click a country to see its topics, people and partners.');
  key(`<span>The country is known for ${Math.round(W.filter(w=>w[CO].length).length/W.length*100)}% of the works</span><span>Zoom with the buttons, two fingers, or Ctrl and the wheel</span>`)}
// gaps
let GP=[];
const GV={m:['by method',()=>MS,w=>w[ME]<0?[]:[w[ME]],'method'],c:['by country',()=>M.countries.slice(0,12).map(c=>c[1]),w=>w[CO].filter(x=>x<12),'country'],t:['by second topic',()=>M.topics.map(t=>t[1]),w=>w[TP],'topic2']};
function sGaps(){kind='gaps';root=null;const[,names,f,kf]=GV[S.gap],cols=names(),nT=M.topics.length,m=M.topics.map(()=>cols.map(()=>0)),R=Array(nT).fill(0),K=cols.map(()=>0);let N=0;
  for(const i of base){const w=W[i],ks=f(w);if(!ks.length)continue;for(const k of ks)for(const t of w[TP]){if(S.gap==='t'&&k===t)continue;m[t][k]++;R[t]++;K[k]++;N++}}
  const mx=cols.map((_,k)=>Math.max(1,...m.map(r=>r[k])));GP=[];const g=css('--card');const mix=d3.interpolateLab(css('--pale'),css('--grey'));
  const rows=d3.range(nT).sort((a,b)=>R[b]-R[a]),ex=(t,k)=>R[t]*K[k]/(N||1);
  $('gaps').innerHTML=`<div class="ctl">${Object.entries(GV).map(([k,v])=>`<button data-g="${k}" aria-pressed="${k===S.gap}">Topics ${v[0]}</button>`).join('')}<button class="pri" id="luck">Surprise me with a gap</button></div><table><thead><tr><th></th>${cols.map(c=>`<th>${esc(c)}</th>`).join('')}</tr></thead><tbody>${rows.map(t=>`<tr><th>${esc(M.topics[t][1])}</th>${cols.map((c,k)=>{if(S.gap==='t'&&t===k)return'<td class="x"></td>';const v=m[t][k],e=ex(t,k),gp=e>=8&&v<e/2;if(gp&&(S.gap!=='t'||t<k))GP.push({t,k,v,e});const bg=mix(Math.sqrt(v/mx[k])),sel=S.topic===t&&S[kf]===k;return`<td><button data-t="${t}" data-k="${k}" class="${gp?'gap':''}${sel?' sel':''}" style="background:${bg};color:${txt(bg)}" aria-label="${esc(M.topics[t][1])}, ${esc(c)}: ${works(v)}${gp?', a gap':''}">${v}</button></td>`}).join('')}</tr>`).join('')}</tbody></table>`;
  GP.sort((a,b)=>(b.e-b.v)-(a.e-a.v));
  crumb('Where research is thin','Numbers are works. A purple cell marks a gap: less than half of what an even mix would give. Click any cell.');
  key('<span>Not every gap is worth filling. Some combinations simply make little sense.</span>')}
$('gaps').onclick=e=>{const b=e.target.closest('button');if(!b)return;if(b.dataset.g)set({gap:b.dataset.g,topic:-1,method:-1,country:-1,topic2:-1,term:-1});else if(b.id==='luck')luck();else set({...FULL,strict:S.strict,y0:S.y0,y1:S.y1,topic:+b.dataset.t,[GV[S.gap][3]]:+b.dataset.k})};
let last=-1;const luck=()=>{const l=GP.slice(0,24);if(!l.length)return;let n;do n=Math.floor(Math.random()*l.length);while(l.length>1&&n===last);last=n;const x=l[n];set({...FULL,strict:S.strict,y0:S.y0,y1:S.y1,topic:x.t,[GV[S.gap][3]]:x.k});$('gaps').querySelector('.sel')?.scrollIntoView({block:'nearest',inline:'nearest'})};
$('gaps').addEventListener('pointermove',e=>{const b=e.target.closest('td button');if(b&&e.pointerType==='mouse')tip(e,`<small>${esc(b.getAttribute('aria-label'))}</small>`);else untip()});$('gaps').addEventListener('pointerleave',untip);
// ---------- years ----------
let timer=0,brush;
function years(){$('allyears').hidden=S.y0<=Y0&&S.y1>=Y1;const w=$('years').clientWidth,h=76,yr=d3.range(Y0,Y1+1),cnt=a=>{const c=yr.map(()=>0);for(const i of a){const y=W[i][YR];if(y>=Y0&&y<=Y1)c[y-Y0]++}return c};
  const s0=[S.y0,S.y1];S.y0=Y0;S.y1=Y1;const all=cnt(pick('all')),mt=cnt(pick());[S.y0,S.y1]=s0;const filt=!free(),x=d3.scaleBand(yr,[0,w]).padding(.15),mx=Math.max(1,...(filt?mt:all)),y=v=>(h-20)*Math.min(1,v/mx),inn=q=>q>=S.y0&&q<=S.y1;
  let sv=d3.select('#years').selectAll('svg').data([0]).join('svg').attr('viewBox',`0 0 ${w} ${h}`).attr('role','img').attr('aria-label','Works per year. Drag to choose years.');
  const v=filt?mt:all;sv.selectAll('rect.y').data(yr).join('rect').attr('class','y').attr('x',q=>x(q)).attr('width',x.bandwidth()).attr('rx',2).attr('fill',q=>inn(q)?css('--mark'):css('--grey')).attr('y',q=>h-20-y(v[q-Y0])).attr('height',q=>y(v[q-Y0]));
  sv.selectAll('text.y').data(yr.filter(q=>q%5===0)).join('text').attr('class','y').attr('text-anchor',q=>q===Y0?'start':'middle').attr('x',q=>q===Y0?0:x(q)+x.bandwidth()/2).attr('y',h-4).text(q=>q);
  if(!brush||brush.w!==w){sv.selectAll('g.br').remove();const g=sv.append('g').attr('class','br'),b=d3.brushX().extent([[0,0],[w,h-20]]).on('end',e=>{if(!e.sourceEvent)return;stop();if(!e.selection){const q=yr.find(z=>d3.pointer(e.sourceEvent,sv.node())[0]<x(z)+x.step());if(S.y0===q&&S.y1===q||q===undefined)set({y0:Y0,y1:Y1});else set({y0:q,y1:q});return}const p=e.selection.map(z=>Math.max(0,Math.min(yr.length-1,Math.floor(z/x.step()))));set({y0:yr[p[0]],y1:yr[p[1]]})}).on('start',()=>stop());g.call(b);brush={w,b,g,x}}
  brush.g.raise();const wide=S.y0<=Y0&&S.y1>=Y1;brush.g.call(brush.b.move,wide?null:[x(S.y0),x(S.y1)+x.bandwidth()])}
function stop(){if(timer){clearInterval(timer);timer=0;$('play').textContent='Play the years'}}
$('play').onclick=()=>{if(timer)return stop();$('play').textContent='Pause';let y=S.y1<Y1&&S.y0<=Y0?S.y1:2004;const step=()=>{y++;set({y0:Y0,y1:y},true);if(y>=Y1)stop()};step();timer=setInterval(step,calm?1200:850)};
$('allyears').onclick=()=>{stop();set({y0:Y0,y1:Y1})};
// ---------- panel ----------
const rows=(a,name,sub,act)=>{const mx=a[0]?.[1]||1;return`<ul>${a.map(([k,v])=>`<li><button class="row" data-a="${act}" data-i="${k}"><span>${esc(name(k))}${sub?.(k)?`<small>${esc(sub(k))}</small>`:''}</span><span>${nf(v)}</span><i style="width:${Math.max(2,v/mx*100)}%"></i></button></li>`).join('')}</ul>`};
const wrow=i=>`<button class="w" data-a="work" data-i="${i}">${esc(W[i][TI])}<small>${esc([W[i][AU],W[i][YR]||'no year',W[i][VE]].filter(Boolean).join(', '))}${W[i][CI]?`. Cited ${nf(W[i][CI])} times`:''}</small></button>`;
const tag=(a,i,t)=>`<button data-a="${a}" data-i="${i}">${esc(t)}</button>`;
const ref=i=>{const w=W[i];return`${w[AU]||'No author'} (${w[YR]||'n.d.'}). ${w[TI]}.${w[VE]?' '+w[VE]+'.':''}${w[UR]?' '+w[UR]:''}`};
function pWork(i){const w=W[i],a=L?L[i][0]:[],b=[];if(L)for(let j=0;j<L.length;j++)if(L[j][0].includes(i))b.push(j);b.sort((p,q)=>W[q][CI]-W[p][CI]);const s=L?L[i][1]:[];
  const sec=(t,l,n)=>l.length?`<h3>${t}</h3>${l.slice(0,n).map(wrow).join('')}${l.length>n?`<p style="font-size:14px;color:var(--soft)">and ${l.length-n} more</p>`:''}`:'';
  return`<button data-a="back">Back to the list</button><p class="lbl" style="margin-top:16px">${esc(M.types[w[TY]])}${w[YR]?', '+w[YR]:''}</p><h2 style="font-size:22px">${esc(w[TI])}</h2><p>${esc(w[AU]||'No author recorded')}</p><p style="color:var(--soft)">${esc(w[VE])}</p>
  <div class="acts">${/^https?:/.test(w[UR])?`<a href="${esc(w[UR])}" target="_blank" rel="noopener">Read at the source</a>`:''}<button data-a="copy" data-i="${i}">Copy reference</button></div>
  <p style="margin-top:12px;font-size:14px;color:var(--soft)">${w[CI]?`Cited ${nf(w[CI])} times worldwide. `:''}${w[OA]?'A free version is known. ':''}${w[OK]===0?'Not yet reviewed, and marked for a closer look.':w[OK]===1?'Found by machine, not yet reviewed by a person.':'From the curated ERN collection.'}</p>
  ${w[TE].length||w[TP].length?`<h3>What it is about</h3><div class="tags">${w[TP].map(t=>tag('topic',t,M.topics[t][1])).join('')}${w[TE].slice(0,7).map(t=>tag('term',t,M.terms[t][0])).join('')}</div>`:''}
  ${w[PE].length?`<h3>People</h3><div class="tags">${w[PE].map(p=>tag('person',p,M.people[p][0])).join('')}</div>`:''}
  ${L?sec('Builds on',a.slice().sort((p,q)=>W[q][CI]-W[p][CI]),5)+sec('Taken up by',b,5)+sec('Reads like',s,4):'<p>Loading its links</p>'}`}
function pGap(){const kf=GV[S.gap][3],t=S.topic,k=S[kf];if(S.view!=='gaps'||t<0||k<0)return'';const g=GP.find(x=>x.t===t&&x.k===k||S.gap==='t'&&x.t===k&&x.k===t),nm=M.topics[t][1];const how=S.gap==='m'?MQ[k]:S.gap==='c'?'in '+M.countries[k][1]:'together with '+M.topics[k][1].toLowerCase().replace(/\bai\b/,'AI');
  const side=top(tally(base.filter(i=>W[i][TP].includes(t)),PE),40).map(p=>p[0]),other=tally(base.filter(i=>S.gap==='m'?W[i][ME]===k:S.gap==='c'?W[i][CO].includes(k):W[i][TP].includes(k)),PE),both=side.filter(p=>other.get(p)).slice(0,4);
  return`<div class="pan"><p class="lbl">${g?'A gap':'No gap'}</p><p style="margin-top:4px">${g?`<b>${esc(nm)}</b>, studied ${esc(how)}: only ${works(hit.length)}. An even mix would give about ${Math.round(g.e)}.`:`<b>${esc(nm)}</b>, studied ${esc(how)}: ${works(hit.length)}, about as many as you would expect or more.`}</p>${both.length?`<p style="margin:12px 0 6px;font-size:14px"><b>${g?'They know both sides':'Active here'}</b></p><div class="tags">${both.map(p=>tag('person',p,M.people[p][0])).join('')}</div>`:''}</div>`}
const STARTS=[['Burnout among players','Jump into one theme',()=>({view:'topics',topic:2,term:M.terms.findIndex(t=>t[0]==='Burnout')})],['Who works on law?','See the network of people',()=>({view:'people',topic:9})],['Research from Indonesia','Topics, people and partners',()=>({view:'world',country:M.countries.findIndex(c=>c[0]==='ID')})],['Show me a gap','A question hardly anyone has asked',()=>null]];
function panel(){const p=$('panel');if(S.work>=0){p.innerHTML=pWork(S.work);p.scrollTop=0;if(cw<1000&&innerWidth<1000)p.scrollIntoView({block:'start',behavior:calm?'auto':'smooth'});return}
  const f=free(),n=hit.length;let h='';
  if(f&&S.view==='topics')h+=`<p class="lbl">Start here</p><h2>What do you want to know?</h2><div class="start">${STARTS.map((s,i)=>`<button data-a="start" data-i="${i}">${s[0]}<small>${s[1]}</small></button>`).join('')}</div><p style="margin:18px 0 0"><span class="stat">${nf(n)}</span><span>works${S.y1<Y1||S.y0>Y0?` from ${S.y0===S.y1?S.y0:S.y0+' to '+S.y1}`:', almost four in five since 2020'}</span></p>`;
  else{const main=S.person>=0?M.people[S.person][0]:S.term>=0?M.terms[S.term][0]:S.topic>=0?M.topics[S.topic][1]:S.country>=0?M.countries[S.country][1]:S.method>=0?MS[S.method]:S.q?`“${S.q}”`:VIEWS.find(v=>v[0]===S.view)[1];
    const what=S.person>=0?'Person':S.term>=0?'Theme':S.topic>=0?'Topic':S.country>=0?'Country':S.q?'Search':'Overview';
    h+=`<p class="lbl">${what}</p><h2>${esc(main)}</h2>${S.person>=0&&M.people[S.person][1]?`<p style="margin-bottom:10px">${esc(M.people[S.person][1])}</p>`:S.topic>=0&&S.term<0?`<p style="margin-bottom:10px">${esc(M.topics[S.topic][2])}</p>`:''}<p><span class="stat">${nf(n)}</span><span>${n===1?'work':'works'}${n>4?`, ${Math.round(young(hit)*100)}% since 2023`:''}</span></p>${pGap()}`}
  if(!n)h+='<p style="margin-top:14px">Nothing matches all of this. Remove one of the filters above.</p>';
  else{
    if(S.person>=0){const c=new Map;for(const[a,b,k]of M.links){if(a===S.person)c.set(b,k);if(b===S.person)c.set(a,k)}if(c.size)h+=`<h3>Publishes with</h3>${rows(top(c,6),i=>M.people[i][0],i=>M.people[i][1],'person')}`}
    if(!f&&S.topic<0)h+=`<h3>Main topics</h3>${rows(top(tally(hit,TP),6),i=>M.topics[i][1],null,'topic')}`;
    if(S.topic>=0&&S.term<0&&S.view!=='topics'){h+=`<h3>Main themes</h3>${rows(top(tally(hit,TE),6),i=>M.terms[i][0],null,'term')}`}
    if(S.person<0){const c=top(tally(hit,PE),6);if(c.length)h+=`<h3>Most works by</h3>${rows(c,i=>M.people[i][0],i=>M.people[i][1],'person')}`}
    if(S.country<0){const c=top(tally(hit,CO),5);if(c.length)h+=`<h3>Countries</h3>${rows(c,i=>M.countries[i][1],null,'country')}`}
    const a=hit.slice().sort(S.sort==='c'?(p,q)=>W[q][CI]-W[p][CI]:(p,q)=>W[q][YR]-W[p][YR]||W[q][CI]-W[p][CI]);
    h+=`<div class="srt"><h3>Works</h3><select id="sort" aria-label="Sort works"><option value="c"${S.sort==='c'?' selected':''}>Most cited</option><option value="y"${S.sort==='y'?' selected':''}>Newest</option></select></div>${a.slice(0,S.shown).map(wrow).join('')}<div class="acts">${a.length>S.shown?'<button data-a="more">Show more</button>':''}<button data-a="copyall">Copy ${a.length>200?'first 200':'all'} as references</button></div>`}
  if(W.some(w=>!w[OK]))h+=`<label class="chk"><input type="checkbox" id="strict"${S.strict?' checked':''}>Leave out works that still need a closer look</label>`;p.innerHTML=h}
const copy=async(b,t)=>{try{await navigator.clipboard.writeText(t);b.textContent='Copied'}catch{b.textContent='Copying is blocked here'}};
$('panel').onclick=e=>{const b=e.target.closest('[data-a]');if(!b)return;const i=+b.dataset.i,a=b.dataset.a;stop();
  if(a==='work')open(i);else if(a==='back')set({work:-1});else if(a==='more'){S.shown+=20;const y=$('panel').scrollTop;panel();$('panel').scrollTop=y}
  else if(a==='copy')copy(b,ref(i));else if(a==='copyall')copy(b,hit.slice().sort((p,q)=>W[q][CI]-W[p][CI]).slice(0,200).map(ref).join('\n'));
  else if(a==='start'){const o=STARTS[i][2]();if(o)set({...FULL,...o});else{set({...FULL,view:'gaps',gap:'m'});luck()}}
  else{const o={[a]:i};if(S.work>=0&&(a==='topic'||a==='term'))o.view='topics';if(a==='topic'){o.term=-1;if(S.view==='gaps')o.view='topics'}if(a==='term'){const t=M.terms[i][1];if(S.topic<0||S.work>=0)o.topic=S.work>=0?(W[S.work][TP].find(x=>x===t)??W[S.work][TP][0]??-1):t;if(S.view==='gaps')o.view='topics'}
    if(a==='person'){if(S.view==='topics'||S.view==='gaps')o.view='people';if(S.work>=0||S.view==='gaps')Object.assign(o,{topic:-1,term:-1,method:-1,topic2:-1,country:-1,q:''});if(S.person>=0)Object.assign(o,{topic:-1,term:-1})}
    if(S.work>=0&&a!=='person')o.person=-1;set(o)}};
$('panel').onchange=e=>{if(e.target.id==='sort'){S.sort=e.target.value;S.shown=8;const y=$('panel').scrollTop;panel();$('panel').scrollTop=y}if(e.target.id==='strict')set({strict:e.target.checked})};
// ---------- search ----------
let cur=-1,opts=[];
function suggest(){const v=norm($('q').value.trim()),s=$('sug');if(v.length<2){s.hidden=true;$('q').setAttribute('aria-expanded',false);return}
  const m=(l,n,k)=>l.map((x,i)=>[x,i]).filter(([x])=>norm(x).split(/[\s-]+/).some((_,j,a)=>a.slice(j).join(' ').startsWith(v))).slice(0,n).map(([x,i])=>({k,i,x}));
  opts=[...m(M.topics.map(t=>t[1]),3,'topic'),...m(M.terms.map(t=>t[0]),5,'term'),...m(M.people.map(p=>p[0]),6,'person'),...m(M.countries.map(c=>c[1]),3,'country')];
  let n=0;for(const x of hay)if(v.split(/\s+/).every(q=>x.includes(q)))n++;opts.push({k:'q',x:`“${$('q').value.trim()}” in titles, names and keywords`,n});cur=-1;
  const nm={topic:'Topic',term:'Theme',person:'Person',country:'Country'};s.innerHTML=opts.map((o,j)=>`<button data-j="${j}" role="option">${esc(o.x)}<small>${o.k==='q'?works(o.n):nm[o.k]}</small></button>`).join('');s.hidden=false;$('q').setAttribute('aria-expanded',true)}
function choose(o){if(!o)return;const q=$('q').value.trim();$('q').value='';$('sug').hidden=true;stop();
  if(o.k==='q')set({...FULL,strict:S.strict,q,view:S.view==='gaps'?'topics':S.view});
  else if(o.k==='term')set({...FULL,strict:S.strict,view:'topics',topic:M.terms[o.i][1]>=0?M.terms[o.i][1]:top(tally(pick('all').filter(i=>W[i][TE].includes(o.i)),TP),1)[0]?.[0]??-1,term:o.i});
  else set({...FULL,strict:S.strict,[o.k]:o.i,view:{topic:'topics',person:'people',country:'world'}[o.k]})}
$('q').oninput=suggest;$('q').onfocus=suggest;
$('q').onkeydown=e=>{const b=[...$('sug').children];if(e.key==='ArrowDown'||e.key==='ArrowUp'){e.preventDefault();cur=(cur+(e.key==='ArrowDown'?1:-1)+b.length)%b.length;b.forEach((x,i)=>x.classList.toggle('on',i===cur));b[cur]?.scrollIntoView({block:'nearest'})}else if(e.key==='Enter'){e.preventDefault();choose(opts[cur<0?(opts[0]&&norm(opts[0].x)===norm($('q').value.trim())?0:opts.length-1):cur])}else if(e.key==='Escape')$('sug').hidden=true};
$('sug').onpointerdown=e=>{const b=e.target.closest('button');if(b){e.preventDefault();choose(opts[+b.dataset.j])}};
document.addEventListener('pointerdown',e=>{if(!e.target.closest('.find'))$('sug').hidden=true});
// ---------- tour ----------
const TOUR=[['Topics come first','Every circle is a topic. Big circles hold many works. The colour shows how new the research is. Point at one to see its closest relatives.',()=>({view:'topics'})],
['Go inside','A click opens a topic. This is mental health, with its themes. The next click leads to the single works.',()=>({view:'topics',topic:2})],
['Follow the people','Lines connect people who publish together. The filter stays on, so you now see who works on mental health.',()=>({view:'people',topic:2})],
['Look around the world','The same works by country. Pick a country and its partners light up.',()=>({view:'world',topic:2})],
['Find a gap','Purple cells are combinations that few people have studied. The button suggests one to you.',()=>({view:'gaps',gap:'m'})],
['Travel in time','Drag across the bars to choose years, or play them and watch the field grow. Your turn.',()=>({view:'topics'})]];
let step=-1;const tour=n=>{step=n;const g=$('guide');stop();if(n<0||n>=TOUR.length){g.hidden=true;set({...FULL,view:'topics'});return}const t=TOUR[n];set({...FULL,...t[2]()});g.hidden=false;g.innerHTML=`<p class="lbl">Step ${n+1} of ${TOUR.length}</p><h3>${t[0]}</h3><p>${t[1]}</p><div><button data-s="-1">Close</button>${n?`<button data-s="${n-1}">Back</button>`:''}<button class="pri" data-s="${n+1}">${n===TOUR.length-1?'Start exploring':'Next'}</button></div>`;g.querySelector('.pri').focus({preventScroll:true});if(n===TOUR.length-1)$('play').click()};
$('src').onclick=()=>$('data').scrollIntoView();
$('tour').onclick=()=>tour(0);$('guide').onclick=e=>{const s=e.target.closest('button')?.dataset.s;if(s!==undefined)tour(+s)};
// ---------- address: every view can be linked ----------
let own='';
function hash(){const h=S.person>=0?'person-'+slug(M.people[S.person][0]):S.term>=0?'theme-'+slug(M.terms[S.term][0]):S.country>=0?'country-'+M.countries[S.country][0].toLowerCase():S.topic>=0?'topic-'+slug(M.topics[S.topic][1]):S.view==='topics'?'':S.view;own=h;try{history.replaceState(null,'',h?'#'+h:location.pathname+location.search)}catch{}}
function route(){const h=location.hash.slice(1);if(h&&h===own)return;const d=h.indexOf('-'),k=h.slice(0,d),v=h.slice(d+1),o={...FULL};
  if(VIEWS.some(x=>x[0]===h))o.view=h;else if(k==='person'){o.person=M.people.findIndex(p=>slug(p[0])===v);o.view='people'}else if(k==='theme'){o.term=M.terms.findIndex(t=>slug(t[0])===v);if(o.term>=0)o.topic=M.terms[o.term][1]>=0?M.terms[o.term][1]:6;o.view='topics'}else if(k==='topic'){o.topic=M.topics.findIndex(t=>slug(t[1])===v);o.view='topics'}else if(k==='country'){o.country=M.countries.findIndex(c=>c[0].toLowerCase()===v);o.view='world'}else o.view='topics';set(o)}
// ---------- start ----------
const pc=f=>Math.round(W.filter(f).length/W.length*100);
load().then(()=>{$('about').innerHTML=`<div><h3>The works</h3><p>${nf(W.length)} works from the ERN literature database, as of 24 December 2026. It brings together the former ERN site, OpenAlex, Crossref, OpenAIRE, CiNii, DOAJ, Europe PMC, ERIC, HAL, DataCite, Semantic Scholar, arXiv and NVA.</p></div><div><h3>Sorted by machine</h3><p>Topics, themes and methods come from words in titles, abstracts and keywords, checked in samples. ${pc(w=>w[TP].length)}% of the works have a topic, ${pc(w=>w[ME]>=0)}% a recognised method, ${pc(w=>w[CO].length)}% a known country. ${nf(W.filter(w=>w[OK]===2).length)} works are curated, from the ERN collection and the ERN conferences. The others were found by machine and still await a review. Works that looked doubtful are left out.</p></div><div><h3>Not a ranking</h3><p>The number of works says nothing about quality. Theses, preprints and conference abstracts count too, people with the same name can be mixed up, and research outside the open indexes is missing. Something missing or wrong, or do you not want to be listed? Write to <a href="mailto:board@esportsresearch.net?subject=Atlas%20of%20esports%20research">board@esportsresearch.net</a>.</p></div>`;
  route();addEventListener('hashchange',route);let w=innerWidth,t;new ResizeObserver(()=>{clearTimeout(t);t=setTimeout(()=>{const s=$('stage');if(s.clientWidth!==cw||s.clientHeight!==ch){kind='';pin=null;scene();years()}},120)}).observe($('stage'));
  new MutationObserver(()=>{kind='';scene();years()}).observe(document.documentElement,{attributes:true,attributeFilter:['data-theme']});matchMedia('(prefers-color-scheme:dark)').addEventListener('change',()=>{kind='';scene();years()});self.atlasReady=1}).catch(e=>{const l=$('load');if(l)l.innerHTML='<b>The atlas could not load</b><span>Reload the page. If you opened the file directly from a folder, it needs a web server.</span>';console.error(e)});
}
