(function(){
"use strict";
// Project-id CSP-veilig uit het data-attribuut (inline scripts zijn geblokkeerd),
// met terugval op de URL-query.
const appEl = document.getElementById('app');
const PROJECT = (appEl && appEl.dataset.project) || new URLSearchParams(location.search).get('project') || '';
const loadingEl = document.getElementById('loading');

fetch('api/graph.php?project=' + encodeURIComponent(PROJECT), { cache: 'no-store' })
  .then(r => r.json())
  .then(data => { if (data.error) throw new Error(data.error); start(data); })
  .catch(err => { loadingEl.textContent = 'Kon de graaf niet laden: ' + err.message; });

function start(D){
  if(!D.nodes || !D.nodes.length){ loadingEl.textContent='Nog geen concepten in dit project — verzamel eerst wat kennis.'; return; }
  document.getElementById('brand').innerHTML = (D.project && D.project.name ? esc(D.project.name) : 'Kennisgraaf') + ' · <b>OKF</b>';

  const FONT='-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif';
  const hueOf={}; D.domains.forEach(d=>hueOf[d.slug]=d.hue);
  function color(dom,l=58,s=62){return `hsl(${hueOf[dom]??120} ${s}% ${l}%)`;}
  const byId=new Map();
  D.nodes.forEach(n=>{n.r=3.2+Math.sqrt(n.degree||0)*1.9; byId.set(n.id,n);});

  // seed posities rond domein-centra
  const domList=D.domains.slice();
  const dcenter={};
  domList.forEach((d,i)=>{const a=i/Math.max(1,domList.length)*Math.PI*2;dcenter[d.slug]={x:Math.cos(a)*380,y:Math.sin(a)*280,a};});
  D.nodes.forEach(n=>{const c=dcenter[n.domain]||{x:0,y:0};
    n.x=c.x+(Math.random()-.5)*160; n.y=c.y+(Math.random()-.5)*160; n.vx=0; n.vy=0;});

  // links
  const L=[];
  D.links.forEach(l=>{const s=byId.get(l.source),t=byId.get(l.target);
    if(s&&t){L.push({s,t,broken:l.broken}); if(!l.broken){(s.adj||(s.adj=[])).push(t);(t.adj||(t.adj=[])).push(s);}}});
  const validL=L.filter(l=>!l.broken);

  /* ---------- canvas + camera ---------- */
  const cv=document.getElementById('cv'),ctx=cv.getContext('2d');
  let DPR=Math.min(2,window.devicePixelRatio||1),W=0,H=0;
  let tx=0,ty=0,k=0.8;
  function resize(){const r=cv.getBoundingClientRect();W=r.width;H=r.height;cv.width=W*DPR;cv.height=H*DPR;}
  window.addEventListener('resize',()=>{resize();autoFit(false);});

  // Pas de hele (zichtbare) graaf in het kader, met wat marge.
  function autoFit(animate){
    if(selected)return;            // niet verspringen terwijl een knoop is geselecteerd
    const ns=D.nodes.filter(visible);
    if(!ns.length||!W||!H)return;
    // Percentiel-begrenzing: negeer enkele uitschieters zodat de hoofdmassa het kader vult.
    const xs=ns.map(n=>n.x).sort((a,b)=>a-b), ys=ns.map(n=>n.y).sort((a,b)=>a-b);
    const q=(arr,p)=>arr[Math.min(arr.length-1,Math.max(0,Math.round(p*(arr.length-1))))];
    const lo=ns.length>=12?0.04:0, hi=ns.length>=12?0.96:1;
    let minX=q(xs,lo),maxX=q(xs,hi),minY=q(ys,lo),maxY=q(ys,hi);
    const pad=64;
    const bw=Math.max(maxX-minX,1),bh=Math.max(maxY-minY,1);
    let nk=Math.min((W-2*pad)/bw,(H-2*pad)/bh);
    nk=Math.min(2.2,Math.max(0.2,nk));
    const cx=(minX+maxX)/2,cy=(minY+maxY)/2;
    const ntx=-cx*nk,nty=-cy*nk;
    if(animate===false){k=nk;tx=ntx;ty=nty;return;}
    const a0=performance.now(),k0=k,tx0=tx,ty0=ty;
    (function an(t){const u=Math.min(1,(t-a0)/420),e=u<.5?2*u*u:1-Math.pow(-2*u+2,2)/2;
      k=k0+(nk-k0)*e;tx=tx0+(ntx-tx0)*e;ty=ty0+(nty-ty0)*e;
      if(u<1)requestAnimationFrame(an);})(a0);
  }

  /* ---------- force-simulatie ---------- */
  let alpha=1, running=true;
  const REST=48, LINKK=0.035, REP=560, GRAV=0.014, DAMP=0.86, CELL=72;
  function step(){
    if(alpha<0.004){running=false;return;}
    alpha*=0.992;
    const grid=new Map();
    const key=(cx,cy)=>cx+'|'+cy;
    for(const n of D.nodes){const cx=Math.round(n.x/CELL),cy=Math.round(n.y/CELL);
      const kk=key(cx,cy);(grid.get(kk)||grid.set(kk,[]).get(kk)).push(n);n._cx=cx;n._cy=cy;}
    for(const n of D.nodes){let fx=0,fy=0;
      for(let dx=-1;dx<=1;dx++)for(let dy=-1;dy<=1;dy++){
        const cell=grid.get(key(n._cx+dx,n._cy+dy));if(!cell)continue;
        for(const m of cell){if(m===n)continue;
          let ddx=n.x-m.x,ddy=n.y-m.y,d2=ddx*ddx+ddy*ddy;
          if(d2===0){ddx=Math.random()-.5;ddy=Math.random()-.5;d2=.01;}
          if(d2>CELL*CELL*4)continue;
          const f=REP/d2;fx+=ddx*f;fy+=ddy*f;}}
      n.vx=(n.vx+fx*alpha)*DAMP; n.vy=(n.vy+fy*alpha)*DAMP;}
    for(const l of validL){let dx=l.t.x-l.s.x,dy=l.t.y-l.s.y,d=Math.hypot(dx,dy)||.01;
      const f=(d-REST)*LINKK*alpha,ux=dx/d*f,uy=dy/d*f;
      l.s.vx+=ux;l.s.vy+=uy;l.t.vx-=ux;l.t.vy-=uy;}
    for(const n of D.nodes){const c=dcenter[n.domain]||{x:0,y:0};
      n.vx+=(c.x-n.x)*GRAV*alpha + (0-n.x)*0.0016*alpha;
      n.vy+=(c.y-n.y)*GRAV*alpha + (0-n.y)*0.0016*alpha;
      if(n!==dragNode){n.x+=n.vx;n.y+=n.vy;}}
  }

  /* ---------- state ---------- */
  const hidden=new Set();
  let selected=null,hover=null,showLabels=true,showBroken=false;
  let query='',matchSet=null;

  /* ---------- render ---------- */
  function visible(n){return !hidden.has(n.domain);}
  function draw(){
    ctx.setTransform(DPR,0,0,DPR,0,0);
    ctx.clearRect(0,0,W,H);
    ctx.save();
    ctx.translate(W/2+tx,H/2+ty);ctx.scale(k,k);
    ctx.lineWidth=1/k;
    const nbr=selected?new Set((selected.adj||[]).map(x=>x.id)):null;
    for(const l of L){
      if(l.broken&&!showBroken)continue;
      if(!visible(l.s)||!visible(l.t))continue;
      const hot=selected&&(l.s===selected||l.t===selected);
      if(l.broken){ctx.strokeStyle='rgba(224,80,80,.30)';ctx.setLineDash([3/k,3/k]);}
      else if(hot){ctx.strokeStyle='rgba(129,140,248,.8)';ctx.setLineDash([]);}
      else{ctx.strokeStyle=selected?'rgba(120,135,150,.06)':'rgba(120,135,150,.15)';ctx.setLineDash([]);}
      ctx.beginPath();ctx.moveTo(l.s.x,l.s.y);ctx.lineTo(l.t.x,l.t.y);ctx.stroke();
    }
    ctx.setLineDash([]);
    for(const n of D.nodes){
      if(!visible(n))continue;
      const dim=(matchSet&&!matchSet.has(n.id))||(selected&&nbr&&n!==selected&&!nbr.has(n.id));
      const a=dim?0.16:1;
      ctx.beginPath();ctx.arc(n.x,n.y,n.r,0,6.2832);
      ctx.fillStyle=color(n.domain,56);ctx.globalAlpha=a;ctx.fill();
      if(n===selected){ctx.globalAlpha=1;ctx.lineWidth=2.4/k;ctx.strokeStyle='#fff';ctx.stroke();}
      else if(n===hover){ctx.globalAlpha=1;ctx.lineWidth=1.6/k;ctx.strokeStyle='#fff9';ctx.stroke();}
      ctx.globalAlpha=1;
    }
    if(showLabels||selected||hover){
      ctx.textAlign='center';ctx.textBaseline='middle';
      for(const n of D.nodes){if(!visible(n))continue;
        const big=n.degree>=6,sel=n===selected||n===hover;
        const show=sel||(showLabels&&(big||k>1.3)&&!(matchSet&&!matchSet.has(n.id)));
        if(!show)continue;
        const fs=(sel?13:big?11:10)/k;
        ctx.font=`${sel?'600 ':''}${fs}px ${FONT}`;
        ctx.globalAlpha=sel?1:.85;
        const t=n.title.length>30?n.title.slice(0,29)+'…':n.title;
        ctx.fillStyle='#0a0d10';ctx.fillText(t,n.x+0.6/k,n.y-n.r-5/k+0.6/k);
        ctx.fillStyle=sel?'#fff':'#cfd8e0';ctx.fillText(t,n.x,n.y-n.r-5/k);
        ctx.globalAlpha=1;
      }
    }
    ctx.restore();
  }
  function loop(){if(running)step();draw();requestAnimationFrame(loop);}

  /* ---------- hit-test + interactie ---------- */
  function toWorld(px,py){return {x:(px-W/2-tx)/k,y:(py-H/2-ty)/k};}
  function pick(px,py){const w=toWorld(px,py);let best=null,bd=1e9;
    for(const n of D.nodes){if(!visible(n))continue;
      const d=Math.hypot(n.x-w.x,n.y-w.y);if(d<Math.max(n.r+4,10)&&d<bd){bd=d;best=n;}}return best;}
  let dragNode=null,panning=false,px0=0,py0=0,moved=false;
  cv.addEventListener('pointerdown',e=>{cv.setPointerCapture(e.pointerId);
    px0=e.clientX;py0=e.clientY;moved=false;
    const n=pick(e.offsetX,e.offsetY);
    if(n){dragNode=n;running=true;alpha=Math.max(alpha,.3);}else{panning=true;}});
  cv.addEventListener('pointermove',e=>{
    const n=pick(e.offsetX,e.offsetY);
    cv.style.cursor=n?'pointer':(panning?'grabbing':'grab');
    if(Math.abs(e.clientX-px0)+Math.abs(e.clientY-py0)>3)moved=true;
    if(dragNode){const w=toWorld(e.offsetX,e.offsetY);dragNode.x=w.x;dragNode.y=w.y;dragNode.vx=0;dragNode.vy=0;}
    else if(panning){tx+=e.clientX-px0;ty+=e.clientY-py0;px0=e.clientX;py0=e.clientY;}
    else{hover=n;tip(n,e.offsetX,e.offsetY);}
  });
  cv.addEventListener('pointerup',e=>{
    if(!moved){const n=pick(e.offsetX,e.offsetY); if(n)select(n); else if(selected)select(null);}
    dragNode=null;panning=false;});
  cv.addEventListener('pointerleave',()=>{hover=null;tip(null);});
  cv.addEventListener('wheel',e=>{e.preventDefault();
    const f=Math.exp(-e.deltaY*0.0012),nk=Math.min(6,Math.max(0.18,k*f));
    const wx=(e.offsetX-W/2-tx)/k,wy=(e.offsetY-H/2-ty)/k;
    tx=e.offsetX-W/2-wx*nk;ty=e.offsetY-H/2-wy*nk;k=nk;},{passive:false});

  const tooltip=document.getElementById('tooltip');
  function tip(n,x,y){if(!n){tooltip.style.opacity=0;return;}
    tooltip.innerHTML=`<div class="t">${esc(n.title)}</div><div class="d">${esc(domLabel(n.domain))} · ${esc(n.type)} · ${n.degree} verb.</div>`;
    tooltip.style.left=(x+14)+'px';tooltip.style.top=(y+14)+'px';tooltip.style.opacity=1;}

  /* ---------- selectie + detailpaneel ---------- */
  function domLabel(s){const d=D.domains.find(x=>x.slug===s);return d?d.label:s;}
  function select(n){selected=n;const det=document.getElementById('detail');
    if(!n){det.classList.remove('open');return;}
    det.classList.add('open');
    document.getElementById('d-title').textContent=n.title;
    document.getElementById('d-desc').textContent=n.description||'';
    const b=document.getElementById('d-badges');b.innerHTML='';
    b.appendChild(badge(n.type,'type'));
    const db=badge(domLabel(n.domain),'dom');db.style.color=color(n.domain,70);b.appendChild(db);
    if(n.level)b.appendChild(badge(n.level,''));
    if(n.aliases&&n.aliases.length)b.appendChild(badge('aka: '+n.aliases.slice(0,3).join(', '),''));
    const md=document.getElementById('d-md');md.innerHTML=renderMd(n.body);
    bindXrefs(md);
    const out=(n.adj||[]);const seen=new Set();const uniq=[];
    out.forEach(t=>{if(!seen.has(t.id)){seen.add(t.id);uniq.push(t);}});
    const inc=D.nodes.filter(m=>m!==n&&(m.adj||[]).includes(n)&&!seen.has(m.id));
    const c=document.getElementById('d-conns');c.innerHTML='';
    if(uniq.length){c.appendChild(connBlock('Verwijst naar ('+uniq.length+')',uniq));}
    if(inc.length){c.appendChild(connBlock('Aangehaald door ('+inc.length+')',inc));}
    centerOn(n);
  }
  function badge(txt,cls){const s=document.createElement('span');s.className='badge '+cls;s.textContent=txt;return s;}
  function connBlock(title,list){const wrap=document.createElement('div');
    const h=document.createElement('div');h.className='ch';h.textContent=title;wrap.appendChild(h);
    list.slice(0,60).forEach(t=>{const p=document.createElement('span');p.className='pill';
      const dd=document.createElement('span');dd.className='d';dd.style.background=color(t.domain,60);
      p.append(dd,document.createTextNode(t.title));
      p.onclick=()=>select(t);wrap.appendChild(p);});return wrap;}
  function centerOn(n){const a0=performance.now(),tx0=tx,ty0=ty,k0=k;
    const tk=Math.max(k,1.1),ttx=-n.x*tk,tty=-n.y*tk;
    (function an(t){const u=Math.min(1,(t-a0)/360),e=u<.5?2*u*u:1-Math.pow(-2*u+2,2)/2;
      k=k0+(tk-k0)*e;tx=tx0+(ttx-tx0)*e;ty=ty0+(tty-ty0)*e;
      if(u<1)requestAnimationFrame(an);})(a0);}
  document.getElementById('d-close').onclick=()=>select(null);

  /* ---------- mini-markdown ---------- */
  function mediaUrl(src){if(/^https?:\/\//i.test(src))return src;
    const p=src.replace(/^\//,'');return 'api/media.php?project='+encodeURIComponent(PROJECT)+'&path='+encodeURIComponent(p);}
  function inline(s){
    s=esc(s);
    s=s.replace(/!\[([^\]]*)\]\(([^)]+)\)/g,(m,alt,u)=>`<img alt="${alt}" src="${mediaUrl(u)}">`);
    s=s.replace(/`([^`]+)`/g,'<code>$1</code>');
    s=s.replace(/\*\*([^*]+)\*\*/g,'<strong>$1</strong>');
    s=s.replace(/(^|[^*])\*([^*]+)\*/g,'$1<em>$2</em>');
    s=s.replace(/\[([^\]]+)\]\(([^)]+)\)/g,(m,t,u)=>{
      const id=resolveRef(u);
      if(id)return `<a class="xref" data-id="${id}">${t}</a>`;
      if(/^https?:/.test(u))return `<a href="${u}" target="_blank" rel="noopener">${t}</a>`;
      return t;});
    return s;
  }
  function resolveRef(u){let t=u.split('#')[0];if(/^https?:/.test(t))return null;
    if(t.startsWith('/'))t=t.slice(1); else t=t.replace(/^\.\//,'');
    t=t.replace(/\.md$/,'');const parts=t.split('/').filter(p=>p&&p!=='..');
    let id=parts.length>=2?parts.slice(-2).join('/'):parts[0];
    return byId.has(id)?id:null;}
  function renderMd(src){
    const lines=(src||'').split('\n');let html='',i=0;
    while(i<lines.length){
      let ln=lines[i];
      if(/^\s*$/.test(ln)){i++;continue;}
      let m;
      if(m=ln.match(/^(#{1,3})\s+(.*)/)){const lvl=m[1].length;html+=`<h${lvl}>${inline(m[2])}</h${lvl}>`;i++;continue;}
      if(/^!\[[^\]]*\]\([^)]+\)\s*$/.test(ln)){html+=`<p>${inline(ln.trim())}</p>`;i++;continue;}
      if(/^>\s?/.test(ln)){let buf=[];while(i<lines.length&&/^>\s?/.test(lines[i])){buf.push(lines[i].replace(/^>\s?/,''));i++;}
        html+=`<blockquote>${inline(buf.join(' '))}</blockquote>`;continue;}
      if(/^\s*\|.*\|\s*$/.test(ln)&&i+1<lines.length&&/^\s*\|?[\s:|-]+\|?\s*$/.test(lines[i+1])){
        const head=ln.split('|').slice(1,-1).map(c=>c.trim());i+=2;const rows=[];
        while(i<lines.length&&/^\s*\|.*\|\s*$/.test(lines[i])){rows.push(lines[i].split('|').slice(1,-1).map(c=>c.trim()));i++;}
        html+='<table><thead><tr>'+head.map(h=>`<th>${inline(h)}</th>`).join('')+'</tr></thead><tbody>'+
          rows.map(r=>'<tr>'+r.map(c=>`<td>${inline(c)}</td>`).join('')+'</tr>').join('')+'</tbody></table>';continue;}
      if(/^\s*[-*]\s+/.test(ln)){let buf=[];while(i<lines.length&&/^\s*[-*]\s+/.test(lines[i])){buf.push(lines[i].replace(/^\s*[-*]\s+/,''));i++;}
        html+='<ul>'+buf.map(x=>`<li>${inline(x)}</li>`).join('')+'</ul>';continue;}
      if(/^\s*\d+\.\s+/.test(ln)){let buf=[];while(i<lines.length&&/^\s*\d+\.\s+/.test(lines[i])){buf.push(lines[i].replace(/^\s*\d+\.\s+/,''));i++;}
        html+='<ol>'+buf.map(x=>`<li>${inline(x)}</li>`).join('')+'</ol>';continue;}
      let buf=[];while(i<lines.length&&!/^\s*$/.test(lines[i])&&!/^(#{1,3}\s|>\s?|\s*[-*]\s|\s*\d+\.\s)/.test(lines[i])&&!/^\s*\|.*\|\s*$/.test(lines[i])&&!/^!\[[^\]]*\]\([^)]+\)\s*$/.test(lines[i])){buf.push(lines[i]);i++;}
      if(buf.length)html+=`<p>${inline(buf.join(' '))}</p>`;
    }
    return html;
  }
  function bindXrefs(root){root.querySelectorAll('a.xref').forEach(a=>{
    a.onclick=ev=>{ev.preventDefault();const n=byId.get(a.dataset.id);if(n)select(n);};});}

  /* ---------- zoeken ---------- */
  const q=document.getElementById('q');
  q.addEventListener('input',()=>{query=q.value.trim().toLowerCase();
    if(!query){matchSet=null;return;}
    matchSet=new Set();
    for(const n of D.nodes){const hay=(n.title+' '+n.slug+' '+(n.aliases||[]).join(' ')+' '+(n.tags||[]).join(' ')+' '+n.description).toLowerCase();
      if(hay.includes(query))matchSet.add(n.id);}
  });
  q.addEventListener('keydown',e=>{if(e.key==='Enter'&&matchSet&&matchSet.size){
    const first=D.nodes.find(n=>matchSet.has(n.id));if(first)select(first);}});

  /* ---------- legenda ---------- */
  const legend=document.getElementById('legend');
  domList.forEach(d=>{const el=document.createElement('div');el.className='leg';el.dataset.slug=d.slug;
    const dot=document.createElement('span');dot.className='dot';dot.style.background=color(d.slug,58);
    const nm=document.createElement('span');nm.className='nm';nm.textContent=d.label;
    const ct=document.createElement('span');ct.className='ct';ct.textContent=d.count;
    el.append(dot,nm,ct);
    el.onclick=()=>{if(hidden.has(d.slug))hidden.delete(d.slug);else hidden.add(d.slug);
      el.classList.toggle('off',hidden.has(d.slug));};
    legend.appendChild(el);});
  document.getElementById('legcount').textContent='('+domList.length+')';

  /* ---------- toolbar ---------- */
  document.getElementById('b-relayout').onclick=()=>{alpha=1;running=true;[700,1600,2800].forEach(ms=>setTimeout(()=>autoFit(true),ms));};
  document.getElementById('b-reset').onclick=()=>{select(null);autoFit(true);};
  document.getElementById('b-labels').onclick=e=>{showLabels=!showLabels;e.target.classList.toggle('on',showLabels);};
  document.getElementById('b-broken').onclick=e=>{showBroken=!showBroken;e.target.classList.toggle('on',showBroken);};

  /* ---------- header-stats ---------- */
  const st=D.stats;
  document.getElementById('headstats').innerHTML=
    `<b>${st.concepts}</b> concepten &nbsp;·&nbsp; <b>${st.links}</b> verbindingen &nbsp;·&nbsp; <b>${st.domains}</b> domeinen &nbsp;·&nbsp; <b>${(st.words||0).toLocaleString('nl-NL')}</b> woorden`;

  /* ---------- domeinkaart ---------- */
  function buildMap(){
    const host=document.getElementById('domainmap');
    const doms=D.domains.slice().sort((a,b)=>b.count-a.count);
    if(!doms.length){host.innerHTML='<p class="dm-title">Nog geen domeinen.</p>';return;}
    const cols=Math.min(4,Math.max(1,Math.ceil(Math.sqrt(doms.length))));
    const colW=235,gap=26,chipH=46,chipGap=14,top=20,padL=20;
    const rows=Math.ceil(doms.length/cols);
    const Wd=padL*2+cols*colW+(cols-1)*gap;
    const Hd=top+rows*(chipH+chipGap)+20;
    const pos={};
    doms.forEach((d,i)=>{const c=i%cols,r=Math.floor(i/cols);const x=padL+c*(colW+gap),y=top+r*(chipH+chipGap);
      pos[d.slug]={x:x+colW/2,y:y+chipH/2,x0:x,y0:y,w:colW,h:chipH};});
    let svg=`<p class="dm-title">Elke chip is een domein (met aantal concepten). Lijndikte = aantal kruisverwijzingen tussen twee domeinen. Klik een domein om het in de conceptgraaf te bekijken.</p>`;
    svg+=`<svg viewBox="0 0 ${Wd} ${Hd}" width="${Wd}" height="${Hd}">`;
    const edges=(D.domainLinks||[]).filter(e=>pos[e.source]&&pos[e.target]).sort((a,b)=>b.weight-a.weight).slice(0,60);
    const mx=Math.max(...edges.map(e=>e.weight),1);
    let elay='';
    edges.forEach(e=>{const p1=pos[e.source],p2=pos[e.target];const x1=p1.x,y1=p1.y,x2=p2.x,y2=p2.y;
      const mxx=(x1+x2)/2;const c=hueOf[e.source]??200;const sw=1+e.weight/mx*7;const op=.14+e.weight/mx*.4;
      elay+=`<path d="M${x1} ${y1} C ${mxx} ${y1}, ${mxx} ${y2}, ${x2} ${y2}" fill="none" stroke="hsl(${c} 60% 60%)" stroke-width="${sw.toFixed(1)}" stroke-opacity="${op.toFixed(2)}"/>`;});
    svg+=`<g>${elay}</g>`;
    doms.forEach(d=>{const pp=pos[d.slug];const col=`hsl(${d.hue} 62% 62%)`;
      svg+=`<g class="dchip" data-slug="${d.slug}">
        <rect class="chipbg" x="${pp.x0}" y="${pp.y0}" width="${pp.w}" height="${pp.h}" rx="10" fill="${col}"/>
        <text class="chiplbl" x="${pp.x0+14}" y="${pp.y0+chipH/2+5}">${esc(d.label)}</text>
        <text class="chipct" x="${pp.x0+pp.w-14}" y="${pp.y0+chipH/2+5}" text-anchor="end">${d.count}</text>
      </g>`;});
    svg+=`</svg>`;
    host.innerHTML=svg;
    host.querySelectorAll('.dchip').forEach(g=>g.onclick=()=>{
      const slug=g.dataset.slug;hidden.clear();domList.forEach(d=>{if(d.slug!==slug)hidden.add(d.slug);});
      document.querySelectorAll('.leg').forEach(el=>el.classList.toggle('off',hidden.has(el.dataset.slug)));
      setView('graph');alpha=Math.max(alpha,.5);running=true;});
  }
  function setView(v){
    document.getElementById('tab-graph').classList.toggle('on',v==='graph');
    document.getElementById('tab-map').classList.toggle('on',v==='map');
    document.getElementById('cv').style.display=v==='graph'?'block':'none';
    document.getElementById('domainmap').style.display=v==='map'?'block':'none';
    if(v==='graph')resize();
  }
  document.getElementById('tab-graph').onclick=()=>setView('graph');
  document.getElementById('tab-map').onclick=()=>setView('map');

  /* ---------- start ---------- */
  resize();buildMap();loop();
  // Vul het kader zodra de layout zich spreidt (en nog een paar keer tijdens settelen).
  [600,1400,2600,4200].forEach(ms=>setTimeout(()=>autoFit(true),ms));
  loadingEl.style.display='none';
  // deeplink ?c=domein/slug
  const mm=location.hash.match(/c=([^&]+)/);if(mm){const n=byId.get(decodeURIComponent(mm[1]));if(n)select(n);}
}

function esc(s){return (s||'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}
})();
