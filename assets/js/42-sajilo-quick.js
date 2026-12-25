/* Sajilo Quick Ticket (ES5), loaded by 42-sajilo-staff.js: docs/ui/SAJILO-CONTRACT.md s5 */
(function(w,d){'use strict';var K=w.SHGSajilo,U=K&&K.u;if(!U)return;
var h=K.h,t=K.t,pk=K.pick,M=K.money,N=K.num,TO=K.toast,Z=null,AI='aria-invalid',QA='/api/quick-ticket.php',
E=U.E,D=U.D,S=U.S,B=U.B,P=U.P,A=U.A,F=U.F,J=U.J,T12=U.T12,chip=U.chip,fld=U.fld,msg=U.msg,post=U.post;
U.tb('s1 s2 s3 back next from to swap board pn mob bm bn sn sell total sent nos again chg net done nomap ag agc agh',{
ne:'रुट र मिति|सिट छान्नुहोस्|पक्का गर्नुहोस्|← पछाडि|अगाडि बढ्नुहोस्|कहाँबाट|कहाँसम्म|उल्टो|चढ्ने ठाउँ|यात्रुको नाम|मोबाइल (टिकट WhatsApp मा)|१० अंकको मोबाइल|नाम लेख्नुहोस्|सिट|टिकट काट्नुहोस्|जम्मा|WhatsApp मा पठाइयो|WhatsApp गएन|अर्को टिकट|विवरण बदलियो — हेरेर फेरि थिच्नुहोस्|नेट छैन|टिकट जारी भयो|सिट नक्सा छैन — कति सिट?|एजेन्ट छान्नुहोस्|Agent code|SHG-… वा OTHER (company)',
hi:'रूट और तारीख|सीट चुनें|||आगे बढ़ें|कहाँ से|कहाँ तक||चढ़ने की जगह||मोबाइल (टिकट WhatsApp पर)|10 अंक का मोबाइल||||कुल|WhatsApp पर भेजा|WhatsApp नहीं गया|अगला टिकट|विवरण बदला — देखकर फिर दबाएँ|नेट नहीं||सीट नक्शा नहीं — कितनी सीट?|एजेंट चुनें||SHG-… या OTHER (company)',
en:'Route & date|Pick seats|Confirm|← Back|Continue|From|To|Swap|Boarding|Name|Mobile (ticket on WhatsApp)|10-digit mobile|Enter the name|seats|Issue ticket|Total|Sent on WhatsApp|WhatsApp not sent|Next ticket|Details changed — check and tap again|No network|Ticket issued|No seat map — how many seats?|Select the agent|Agent code|SHG-… or OTHER (company)'});
K.register('quick',function(root,dt){var q=dt.quick||{},R=A(q.routes),ds=A(q.dates),p=D('page'),CS={'X-CSRF-Token':dt.csrf||''},AG=A(q.agents),
own=q.agent_code||(dt.role==='agent'?dt.code:''),td=ds[0]||U.ist(),tm=ds[1]||U.ist(1),s={n:1,r:0,date:td,dm:'today',pk:[],cnt:1,nm:'',ph:'',cc:'IN',ag:'',bd:'',dt:'flat',dv:0},
/* 4 Dec 2026 (ux2, owner: "ticket katda discount ni"): a big discount box on the confirm step, only where SmartBook allows one (#sjDiscCfg); the server (QuickTicket::sell) caps it and takes an agent's from commission */
PL=w.SHGPals?w.SHGPals({box:'sj-field',chip:'sj-btn'}):Z,DC=d.getElementById('sjDiscCfg'),DCAP=DC?+DC.getAttribute('data-cap')||0:0;
if(!R.length){R=[{direction:'toNepal',from:'Gujarat',to:'Rupaidiha'},{direction:'toIndia',from:'Rupaidiha',to:'Gujarat'}];
F(dt.buses,function(b){var r=R[/rupaidiha|nepal/i.test(b.to)?0:1];r.from=b.from;r.to=b.to;});}
function rt(){return R[s.r]||{};}
function kk(){return rt().direction+'|'+s.date;}
function js(){var r=rt();return dt.mock?r.seats||q.seats:s.date===td&&(r.seats||!s.r&&q.seats);}
function cnt(){return s.se?s.pk.length:s.cnt;}
function sum(){var x=0;F(s.se,function(a){if(a&&s.pk.indexOf(a.no)>=0)x+=+a.price||0;});return x;}
function bad(e,m){e.setAttribute(AI,'true');e.focus();TO(t(m));}
function go(n){s.n=n;draw();w.scrollTo(0,0);}
function dr(n){if(s.n===n)draw();}
function draw(){p.textContent='';
P(p,U.head(s.n>1&&!s.res&&B('chip',t('back'),function(){go(s.n-1);},{style:'background:none;border-color:currentColor;color:inherit'}),t(s.res?'done':'s'+s.n),Z,s.n+'/3'),K.steps(3,s.n));
(s.res?done:[0,st1,st2,st3][s.n])();}
function dd(k,v){return chip(t(k),s.dm===k,function(){s.dm=k;s.date=v;draw();});}
function st1(){var r=rt(),dc=D('chips'),e;
P(p,D('route',[D('route__from',[h('small',Z,t('from')),h('b',Z,r.from)]),R.length>1&&B('route__swap','⇄',function(){s.r=(s.r+1)%R.length;s.bd='';draw();},{'aria-label':t('swap')}),D('route__to',[h('small',Z,t('to')),h('b',Z,r.to)])]),dc);
P(dc,dd('today',td),dd('tomorrow',tm),chip('📅 '+t('date'),s.dm==='pick',function(){s.dm='pick';draw();d.getElementById('sjD').focus();}));
if(s.dm==='pick'){e=h('input',{type:'date',id:'sjD',min:td,max:q.max_date,value:s.date});e.onchange=function(){if(e.value)s.date=e.value;};P(p,fld(t('date'),e,'sjD'));}
P(p,K.cta(t('next')+' ›',function(){if(!s.date||s.date<td||q.max_date&&s.date>q.max_date)TO(t('date'));else go(2);}));}
function grid(v){var L=v.layout,W=v.labels||{},o=[],c=0,av=A(v.available),fe=A(v.female);
F(L&&L.decks,function(dk){F(dk.rows,function(y){var a=L.singleSide==='left'?A(y.right).concat([Z],A(y.left)):A(y.left).concat([Z],A(y.right));c=Math.max(c,a.length);
F(a,function(n){o.push(n==Z?Z:{no:n,lb:W[n],state:av.indexOf(n)<0?'booked':'free',ladies:fe.indexOf(n)>=0});});});});
s.cols=c;return o.length?o:0;}
function load(k,keep){var r=rt();s.st=1;
function ok(){if(s.key===k){s.st=2;dr(2);}}
post(QA,{action:'plan',direction:r.direction,date:s.date,boarding:s.bd},CS).then(function(x){var v=x.j.data;if(s.key!==k)return;
if(!x.j.ok||!v){s.st=3;s.er=msg(x.j);return dr(2);}
s.pl=v;s.bl=A(v.stops);s.bd=String(v.boarding||'').split(' @ ')[0]||s.bd;s.bus={name:v.busName||v.busNumber,dep:v.depTime};r.from=v.from||r.from;r.to=v.to||r.to;
if(keep)return ok();
return fetch('/api/seats.php?routeId='+v.routeId+'&date='+v.date+'&labels=1&scheduleId='+(v.scheduleId||0),{credentials:'same-origin'}).then(function(y){return y.json();})
.then(function(j){s.se=grid(j.data||{});},function(){s.se=0;}).then(ok);},function(){if(s.key===k){s.st=3;s.er=t('net');dr(2);}});}
function st2(){var k=kk(),c=D('card'),b,g,x,nm,ph,cc,ct,e,bl;
if(s.key!==k){s.key=k;s.pk=[];s.pl=Z;s.se=js();s.cols=q.cols;s.st=2;
if(s.se){s.bl=A(rt().boarding||q.boarding);s.bus=rt().bus||q.bus;}else{s.bl=[];load(k);}}
bl=A(s.bl);if(!s.bd&&bl[0])s.bd=bl[0].name;
if(bl.length>1){e=h('select',{id:'sjB'});F(bl,function(o){P(e,h('option',{value:o.name,selected:o.name===s.bd},J([o.short||o.name,T12(o.time)])));});
e.onchange=function(){s.bd=e.value;s.ck=0;if(s.pl){load(k,1);draw();}};P(p,fld(t('board'),e,'sjB'));}
else if(bl[0])P(p,E('p','muted',t('board')+': '+J([bl[0].name,T12(bl[0].time)])));
P(p,c);
if(s.st===1)return P(c,K.skel(4));
if(s.st===3)return P(c,K.empty('🗺️',s.er),K.btn(t('retry'),function(){s.key=0;draw();}));
b=s.bus||{};P(c,S('bus__t',J([b.name,T12(b.dep),pk(b,'type')])));
nm=h('input',{id:'sjN',autocomplete:'name',value:s.nm});nm.oninput=function(){s.nm=nm.value;};
cc=h('select',{'aria-label':'+91 / +977',style:'flex:0 0 auto'},[h('option',{value:'IN'},'🇮🇳 +91'),h('option',{value:'NP',selected:s.cc==='NP'},'🇳🇵 +977')]);cc.onchange=function(){s.cc=cc.value;};
ph=h('input',{id:'sjP',type:'tel',inputmode:'numeric',autocomplete:'tel-national',maxlength:'10',value:s.ph});ph.oninput=function(){s.ph=ph.value=ph.value.replace(/\D/g,'').slice(0,10);};
ct=K.cta('',function(){nm.removeAttribute(AI);ph.removeAttribute(AI);
if(!cnt())TO(t('s2'));else if(s.nm.trim().length<2)bad(nm,'bn');else if(!/^\d{10}$/.test(s.ph))bad(ph,'bm');else go(3);});
function up(){var v=dt.mock&&sum();ct.textContent=t('next')+' · '+N(cnt())+' '+t('sn')+(v?' · '+M(v):'');}
if(s.se){g=K.seatGrid(s.se,s.cols||q.cols,function(l){s.pk=[];F(l,function(z){s.pk.push(z.no);});up();});
x=s.pk;s.pk=[];F([].slice.call(g.el.children),function(y){if(!y.disabled&&x.indexOf(y.getAttribute('data-no'))>=0)y.click();});P(c,g.el,g.legend);}
else{x=D('chips');F([1,2,3,4,5,6],function(n){P(x,chip(N(n),s.cnt===n,function(){s.cnt=n;F([].slice.call(x.children),function(y,i){y.setAttribute('aria-pressed',String(i+1===n));y.classList.toggle('is-on',i+1===n);});up();}));});
P(c,E('p','muted',t('nomap')),x);}
P(p,fld(t('pn'),nm,'sjN'),fld(t('mob'),D('row',[cc,ph]),'sjP'),ct);up();}
function rw(ic,v){return D('row',[S(0,ic,1),h('b',{style:'text-align:right'},v)]);}
function st3(){var r=rt(),c=D('card'),n=cnt(),k=kk()+s.bd+n+s.pk.join(),f,v,sn,bt,e;P(p,c);
if(!dt.mock){if(s.ck!==k){s.ck=k;s.cf=Z;
post(QA,{action:'plan',direction:r.direction,date:s.date,boarding:s.bd,seats:n,prefer:s.pk},CS).then(function(x){s.cf=x.j.ok&&x.j.data||{er:msg(x.j)};if(s.ck===k)dr(3);},function(){s.cf={er:t('net')};if(s.ck===k)dr(3);});}
if(!s.cf)return P(c,K.skel(3));
if(s.cf.er)return P(c,K.empty('⚠️',s.cf.er),K.btn(t('retry'),function(){s.ck=0;draw();}));}
f=s.cf&&!dt.mock?s.cf:{};v=dt.mock?sum():+(f.fare||{}).total||0;sn=A(f.seatLabels||f.seats).length?f.seatLabels||f.seats:s.pk;
P(c,rw('🚌',r.from+' → '+r.to),rw('📅',f.dateLabel||s.date),rw('📍',J([f.boardingName||s.bd,T12(f.boardingTime)])),rw('💺',sn.join(', ')||N(n)),rw('👤',s.nm.trim()),rw('📱',(s.cc==='NP'?'+977 ':'+91 ')+s.ph),v&&rw(t('total'),M(v)),v&&D('muted',K.npr(v)));
var dl,dvI;function dsum(){var raw=s.dt==='percent'?v*s.dv/100:s.dv,cd=Math.round(Math.max(0,Math.min(raw,v*DCAP/100,v)));return [cd,raw];}
function dup(){var r2=dsum(),cd=r2[0];dl.textContent=cd?'🏷️ छुट · Discount '+M(cd)+'  →  तिर्ने · Pay '+M(v-cd)+(r2[1]>cd+0.5?'  (max '+DCAP+'%)':''):'छुट छैन · No discount';if(bt)bt.textContent=t('sell')+' · '+M(v-cd);}
if(DC&&v&&DCAP>0&&!dt.mock){dvI=h('input',{id:'sjDisc',type:'number',min:'0',step:'1',inputmode:'numeric',placeholder:'0',value:s.dv?String(s.dv):'',autocomplete:'off',style:'font-size:26px;font-weight:700;min-height:58px;width:100%;box-sizing:border-box;border-radius:14px;padding:0 14px;color:#0f172a;background:#fff;border:2px solid #F07C1F'});
dvI.oninput=function(){s.dv=Math.max(0,+dvI.value||0);dup();};dl=h('p',{style:'font-size:18px;font-weight:700;margin:8px 0 0'},'');
var tg=D('chips');F([['flat','₹ रकम · Amount'],['percent','% प्रतिशत · Percent']],function(o){P(tg,chip(o[1],s.dt===o[0],function(){s.dt=o[0];draw();}));});
var qc=D('chips');F([['flat',20],['flat',50],['flat',100],['flat',200],['percent',5],['percent',10],['', 0]],function(o){if(o[0]==='percent'&&o[1]>DCAP)return;P(qc,chip(o[0]?(o[0]==='flat'?'₹'+o[1]:o[1]+'%'):'✕ हटाउनु · Clear',o[0]&&s.dt===o[0]&&s.dv===o[1],function(){if(o[0])s.dt=o[0];s.dv=o[1];draw();}));});
P(p,h('div',{'class':'card',style:'border:2px solid #F07C1F'},[h('label',{'for':'sjDisc',style:'display:block;font-size:19px;font-weight:800;margin:0 0 8px'},'🏷️ छुट · Discount (ऐच्छिक · optional)'),tg,dvI,qc,dl,DC.getAttribute('data-agent')==='1'?h('p',{'class':'muted',style:'font-size:14px;margin:6px 0 0'},'Cash मात्र · तपाईंको कमिसनबाट कट्छ · Cash only, from your commission'):null]));}
if(!own){if(AG.length){e=h('select',{id:'sjA'},h('option',{value:''},'—'));F(AG,function(o){P(e,h('option',{value:o.code,selected:o.code===s.ag},o.name||o.code));});}
else e=h('input',{id:'sjA',value:s.ag,autocomplete:'off',placeholder:t('agh'),style:'text-transform:uppercase'});
e.onchange=e.oninput=function(){s.ag=e.value.trim().toUpperCase();e.removeAttribute(AI);};P(p,fld(t(AG.length?'ag':'agc'),e,'sjA'));}
if(PL){PL.sync(n);P(p,PL.el);}
bt=K.cta(t('sell')+(v?' · '+M(v):''),function(){if(dt.mock)return TO(t('demo'));if(e&&!s.ag)return bad(e,'ag');if(bt.disabled)return;bt.disabled=true;bt.classList.add('is-busy');
function un(){bt.disabled=false;bt.classList.remove('is-busy');}
var sb={action:'sell',name:s.nm.trim(),phone:s.ph,country:s.cc,seats:n,prefer:s.pk,seatNos:s.pk,direction:r.direction,date:s.date,boarding:s.bd,agentCode:own||s.ag,pay:q.pay,discountType:s.dv>0?s.dt:'',discountValue:s.dv>0?s.dv:0,
expect:{date:f.date,direction:f.direction,boardingCode:f.boardingCode,seats:f.seatCount||n,total:v}},TA=w.SHGTicketActs,pn=PL&&PL.list(n);if(pn)sb.passengers=pn;if(TA)sb.idem=TA.saleKey(sb);
post(QA,sb,CS).then(function(x){if(TA&&TA.saleDone(x.j)){if(PL&&x.j.fields&&x.j.fields.first)PL.drop(x.j.fields.first.people);un();return bt.click();}
var j=x.j,c=j.fields&&j.fields.code==='plan_changed';if(j.ok){s.res=j.data||{};return draw();}un();
if(c){s.cf=j.fields.plan;if(!s.cf)s.ck=0;draw();}TO(c?t('chg'):msg(j));},function(){un();TO(t('net'));});});P(p,bt);if(dl)dup();}
/* hi2 (12 Dec 2026): ticket did not go on WhatsApp (Meta billing) -> the customer scans, sends "hi", the ticket comes free (includes/waqueue.php) */
function hiQr(x,wa){var q=String((w.SHG_BOOT||{}).waHi||'').replace(/\D/g,'');if(wa.sent||q.length<10||!x.pnr)return Z;var l='https://wa.me/'+q+'?text='+encodeURIComponent('Hi '+x.pnr);
return h('div',{'class':'card',style:'display:flex;gap:12px;align-items:center'},[h('img',{src:'/qr/?scale=5&data='+encodeURIComponent(l),width:'132',height:'132',alt:'WhatsApp QR',style:'flex:none;background:#fff;border-radius:8px'}),
h('div',{style:'font-size:13px;line-height:1.45'},[h('b',Z,'📲 यात्रुको फोनले स्क्यान → "hi" → टिकट'),h('div',Z,'यात्रुले QR स्क्यान गरेर "hi" पठाए टिकट WhatsApp मा आफैं आउँछ (निःशुल्क)।'),h('a',{href:l,target:'_blank',rel:'noopener',style:'font-weight:700'},'wa.me/'+q)])]);}
function done(){var x=s.res,wa=x.whatsapp||{},n=[];F(A(x.seats).length?x.seats:s.pk,function(z){n.push(z.no||z);});var nl=x.seatLabels||n;
P(p,D('card',[S('muted','PNR'),h('b',{style:'display:block;font-size:28px'},x.pnr),S('bus__s',J([x.route,x.dateLabel,nl.join(', '),x.totalLabel])),h('p',Z,(wa.sent?'✅ ':'⚠️ ')+t(wa.sent?'sent':'nos'))]),hiQr(x,wa),
w.SHGTicketActs&&w.SHGTicketActs.row(x.acts)||(x.viewUrl||x.adminUrl)&&E('a','btn','🎫 '+t('view'),{href:x.viewUrl||x.adminUrl}),x.adminUrl&&A(x.people).some(function(z){return z.filler;})&&E('a','btn','✏️ साथीको नाम · Add names',{href:x.adminUrl+'#qe-name'}),K.cta(t('again'),function(){
F(s.se,function(a){if(a&&n.indexOf(a.no)>=0)a.state='booked';});s.res=s.ck=0;if(!dt.mock)s.key=0;s.pk=[];s.nm=s.ph='';s.dv=0;if(PL)PL.clear();if(!own)s.ag='';go(1);}));}
P(root,p);draw();
/* sj2: the old SmartBook book bar (#sbBar, a different seat) hides while this card is on screen (phones: there it is a fixed bar; on desktop it is a plain row and stays); scroll to the old form and it is back */
var sb=d.getElementById('sbBar');if(sb&&w.IntersectionObserver)new IntersectionObserver(function(es){sb.style.display=es[0].isIntersecting&&getComputedStyle(sb).position==='fixed'?'none':'';},{rootMargin:'-90px 0px 0px 0px'}).observe(root);});
}(window,document));
