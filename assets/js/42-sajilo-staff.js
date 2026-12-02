/* Sajilo staff homes (ES5): adapt + agent + admin + loader. docs/ui/SAJILO-CONTRACT.md s5 */
(function(w,d){'use strict';var K=w.SHGSajilo;if(!K||K.adapt)return;
var h=K.h,t=K.t,pk=K.pick,M=K.money,N=K.num,TO=K.toast,Z=null,REG={},rg=K.register,AD='/admin/',SB=AD+'smartbook.php';
function tb(ks,x){var o={},l,a,i;ks=ks.split(' ');for(l in x){a=x[l].split('|');o[l]={};for(i=0;i<ks.length;i++)if(a[i])o[l][ks[i]]=a[i];}K.add(o);}
tb('hey owe get even wbal comm cash dro drc buses nobus open filling full late nt qk mt tdn wal wals drw scan scs sell tk bus agt k_sales k_tk k_bus k_ag todo done nv d_payouts d_deposits d_kyc d_payments d_late_buses d_health find ph login nol old',{
ne:'नमस्ते 🙏|कम्पनीलाई तिर्न बाँकी|तपाईंले पाउने|हिसाब मिल्यो|Wallet ब्यालेन्स|आजको commission|आजको नगद|दराज खुला|दराज बन्द|आजका बस|आज बस छैन|खुला|भरिँदै|भरियो|मिनेट ढिला|नयाँ टिकट|३ step मा बुक|मेरा टिकट|आज # वटा|पैसा / Wallet|Top-up · Payout|दराज / Drawer|स्क्यान|QR टिकट जाँच|🎫 नयाँ टिकट काट्नुहोस्|टिकट|बस|Agent|बिक्री|टिकट|चलिरहेका बस|Agent active|तपाईंले गर्नुपर्ने|सबै काम सकियो ✓|# वटा|Agent payout स्वीकृत|Agent जम्मा जाँच|नयाँ Agent KYC जाँच|भुक्तानी जाँच बाँकी|ढिला बस|System health|छिटो खोज|टिकट नं, मोबाइल वा Agent ID|Login गर्नुहोस्|पहिले Login गर्नुहोस्|पुरानो Home',
hi:'|कंपनी को देना बाकी|आपको मिलना है|हिसाब बराबर||आज का commission|आज का नकद||दराज बंद|आज की बसें|आज बस नहीं||भर रही|भर गई|मिनट देर|नया टिकट|3 step में बुक|मेरे टिकट|आज #|||||स्कैन||🎫 नया टिकट काटें||||||चल रही बसें||आपके काम|सब काम हो गया ✓|# बाकी||Agent जमा जाँच|नए Agent KYC जाँच|भुगतान जाँच बाकी|देर वाली बसें||जल्दी खोजें|टिकट नं, मोबाइल या Agent ID|Login करें|पहले Login करें|पुराना Home',
en:"Hello 🙏|You owe the company|Company owes you|All settled|Wallet balance|Today's commission|Today's cash|Drawer open|Drawer closed|Today's buses|No bus today|Open|Filling|Full|min late|New ticket|Book in 3 steps|My tickets|# today|Money / Wallet|Top-up · Payout|Drawer|Scan|Check a QR ticket|🎫 Sell a ticket|Tickets|Buses|Agents|Sales|Tickets|Buses running|Agents active|Your to-do|All done ✓|# to do|Approve agent payouts|Check agent deposits|Check new agent KYC|Payments to check|Late buses|System health|Quick search|Ticket no, mobile or Agent ID|Sign in|Please sign in first|Classic home"});
function E(g,c,x,a){a=a||{};if(c)a['class']='sj-'+c;return h(g,a,x);}
function D(c,x){return E('div',c,x);}
function S(c,x,z){return E('span',c,x,z&&{'aria-hidden':'true'});}
function B(c,l,f,a){a=a||{};a.type='button';a.on={click:f};return E('button',c,l,a);}
function P(e){for(var i=1;i<arguments.length;i++)if(arguments[i])e.appendChild(arguments[i]);return e;}
function A(x){return Array.isArray(x)?x:[];}
function F(a,f,m){a=A(a).slice(0,m||1e3);for(var i=0;i<a.length;i++)f(a[i],i);return a.length;}
function J(a){return a.filter(function(x){return x||x===0;}).join(' · ');}
function T12(s){var m=/^(\d\d?):(\d\d)/.exec(s||'');return m?(m[1]%12||12)+':'+m[2]+(m[1]<12?' AM':' PM'):s||'';}
function head(hi,nm,sub,av,ex){return D('head',[D('row',[D(0,[hi&&S('head__hi',hi),E('h1','head__name',nm||''),sub&&S('head__sub',sub)]),S('avatar',av||'',1)]),ex]);}
function H2(x){return E('h2','h',x);}
function chip(l,on,f){return B('chip'+(on?' is-on':''),l,f,{'aria-pressed':!!on+''});}
function fld(l,el,id){return D('field',[h('label',{'for':id},l),el]);}
function msg(j){var f=j.fields,k;for(k in f||{})if(k!=='code'&&typeof f[k]==='string')return f[k];return j.error||j.message||t('error');}
function post(u,b,x){var H={'Content-Type':'application/json'},k;for(k in x)H[k]=x[k];
return fetch(u,{method:'POST',credentials:'same-origin',headers:H,body:JSON.stringify(b)}).then(function(r){
return r.json().catch(function(){return{error:'HTTP '+r.status};}).then(function(j){return{st:r.status,j:j||{}};});});}
function ist(n){return new Date(Date.now()+198e5+864e5*(n||0)).toISOString().slice(0,10);}
var IC={};F('ticket🎫 bus🚌 users👥 user👤 dashboard📊 home🏠 wallet💰 card💳 chart📈 cog⚙️ shield🛡️ msg💬 star⭐ ledger📒 clock⏰ calendar📅 building🏢 road🛣️ doc📄 camera📷 seat💺 globe🌐 clipboard📋 id🪪 plus➕ mail✉️ refund↩️ grid▦ trophy🏆 notepad🗒️ theme🎨 sparkle✨'.split(' '),function(x){var m=/^([a-z]+)(.+)$/.exec(x);IC[m[1]]=m[2];});
function ic(x){x=String(x||'');return /[^\x00-\x7f]/.test(x)?x:IC[x.split('-')[0]]||'•';}
function ini(n){return String(n||'').split(/\s+/).filter(Boolean).slice(0,2).map(function(x){return x.charAt(0);}).join('').toUpperCase();}
function T(k,ic,hr,sub){return{key:k,icon:ic,label:t(k),sub:sub,href:hr};}
function pth(u){u=String(u||'').split(/[?#]/)[0];return u&&!/^[\/#]/.test(u)?AD+u:u;}
/* may this person open href? x.more = every page RoleMenu lets them open (perm-filtered); smartbook / search are not in
   the menu, so they stand on bookings.view (bookings.php or quick-ticket.php). No rows (rev-1, superadmin) = no gate. */
function can(m,r){var s={},n=0;if(r!=='superadmin')F(m,function(o){F(o&&o.items||[o],function(i){var p=pth(i&&i.href);if(p){s[p]=1;n++;}});});
return function(o){var p=pth(o&&o.href);return !n||p.charAt(0)!=='/'||/^\/admin\/(agent-)?home\.php$/.test(p)||!!(p===SB||p===AD+'search.php'?s[AD+'bookings.php']||s[AD+'quick-ticket.php']:s[p]);};}
function adapt(x){x=x||{};var r=x.role||'',ag=r==='agent',ct=r==='counter',td=x.today||{},nb=td.numbers,w0=x.wallet,dv=x.driver||{},st=A(x.stops),ga=x.gps_age_s,
n=td.tickets!=Z?t('tdn').replace('#',N(td.tickets)):'',G=[],gm={},MO={key:'more',icon:'☰',label:t('more'),href:'#more'},v,ok=can(x.more,r);
v={v:x.v,mock:!!x.mock,lang:x.lang,now:x.now,csrf:x.csrf||'',role:r,code:x.code||'',raw:x,quick:x.quick,guest:r==='guest',
currency:x.currency||{npr_per_inr:+x.npr_per_inr||0},
user:x.user||{name:x.name||'',code:x.code||'',initials:ini(x.name),role_label:ag?'Agent':ct?'Counter':/^(operations|office|admin|superadmin|manager)$/.test(r)?'Office/Admin':r},
tiles:x.tiles||[T('nt','🎫',SB,t('qk')),T('mt','📋',AD+'bookings.php?mine=1',n),ct?T('drw','💵',AD+'shift.php',t(x.drawer?'dro':'drc')):ag?T('wal','💰',AD+'settlements.php',t('wals')):T('buses','🚌',AD+'bus-control.php'),T('scan','📷',AD+'scan.php',t('scs'))],
buses:A(x.buses).map(function(b){var A0=b.dep_time!=Z||b.seats_left!==void 0,f=A0?b.seats_left:b.free,o=A0?b.total_seats:b.total,dl=+b.delay_minutes||0;
return{from:b.from||'',to:b.to||'',dep:b.dep_time||b.dep,bus_no:b.bus_no,href:b.href,free:f,total:o,
state:A0?(f==Z?'open':f<=0?'full':o&&f/o<.25?'filling':'open'):/^(full|filling)$/.test(b.state)?b.state:'open',
s:J([T12(b.dep_time||b.dep),f!=Z&&N(f)+(o?' / '+N(o):'')+' '+t('seats_free'),b.bus_no]),late:dl>0?'⏱ '+N(dl)+' '+t('late'):''};}),
kpis:x.kpis||nb&&[['sales','k_sales','money'],['tickets','k_tk','int'],['buses_running','k_bus','int'],['active_agents','k_ag','int']].map(function(a){var o=nb[a[0]]||{},nl=o.value==Z;
return{key:a[0],label:t(a[1]),format:a[2],value:nl?0:+o.value,prev:nl||o.yesterday==Z?Z:+o.yesterday,nil:nl};}),
todo:x.todo||A(td.todo).filter(function(o){return +o.n>0;}).map(function(o){var k=o.key;
return{key:k,text:t('d_'+k)==='d_'+k?k:t('d_'+k),sub:t('nv').replace('#',N(o.n)),href:o.href,tone:+o.critical>0||k==='late_buses'?'warn':'info'};}),
search:x.search||{action:AD+'search.php',param:'q',placeholder:t('ph')}};
if(w0&&w0.balance!=Z)v.wallet={k:'wbal',l:t('wbal'),big:M(w0.balance),np:+w0.balance,rl:t('comm'),rb:w0.commission_today!=Z?M(w0.commission_today):'',href:w0.href};
else if(ag&&w0){n=+w0.net||0;v.wallet={k:n>0?'owe':n<0?'get':'even',big:M(Math.abs(n)),np:Math.abs(n),rl:t('comm'),rb:td.commission!=Z?M(td.commission):'',href:AD+'settlements.php'};v.wallet.l=t(v.wallet.k);}
else if(ct)v.wallet={k:'cash',l:t('cash'),big:td.cash!=Z?M(td.cash):'—',sub:t(x.drawer?'dro':'drc'),rl:'UPI',rb:td.upi!=Z?M(td.upi):'',href:AD+'shift.php'};
v.admin=!!v.kpis;
v.nav=x.nav||(v.admin?[{key:'home',icon:'📊',label:t('today'),href:AD+'home.php'},{key:'bus',icon:'🚌',label:t('bus'),href:AD+'bus-control.php'},{key:'agents',icon:'👥',label:t('agt'),href:AD+'team.php?tab=agents'},MO]
:[{key:'home',icon:'🏠',label:'Home',href:AD+(ag?'agent-':'')+'home.php'},{key:'tickets',icon:'🎫',label:t('tk'),href:SB},ct?{key:'wallet',icon:'💵',label:t('drw'),href:AD+'shift.php'}:ag?{key:'wallet',icon:'💰',label:'Wallet',href:AD+'settlements.php'}:{key:'bus',icon:'🚌',label:t('bus'),href:AD+'bus-control.php'},MO]);
if(!x.tiles)v.tiles=v.tiles.filter(ok);if(!x.nav)v.nav=v.nav.filter(ok);if(!x.search&&!ok({href:AD+'search.php'}))v.search=Z;v.sell=ok({href:SB});if(v.wallet&&!ok(v.wallet))v.wallet.href=Z;
if(!x.tiles)F(x.more,function(o){var p=pth(o&&o.href),k=v.tiles.length,L;if(k<4&&/^\/admin\//.test(p)&&!/(home|quick-ticket)\.php$/.test(p)&&!v.tiles.some(function(b){return pth(b.href)===p;})){
L=String(o.label||p).split(' · ');v.tiles.push({key:'m'+k,icon:ic(o.icon),label_ne:L[0],label_en:L[L.length-1],href:o.href});}});
if(A(x.more)[0]&&x.more[0].items)G=x.more;else F(x.more,function(o){var g=o.group||'';if(!gm[g])G.push(gm[g]={group:g,items:[]});gm[g].items.push({icon:ic(o.icon),label:o.label||o.href,href:o.href});});
v.more=G.length?G:[{group:'',items:[{icon:'🗂️',label:t('old'),href:AD+'home.php?classic=1'}]}];
v.driver=dv.gps||dv.quick||dv.stops?dv:{bus_no:x.bus_no||'',driver_name:dv.name||x.name||'',route:st.length?st[0].name+' → '+st[st.length-1].name:'',duty:x.duty||(x.trip?'on':'off'),
gps:{ok:ga!=Z&&ga<120,age_s:ga},speed_kmh:x.speed_kmh,next_stop:x.next_stop?{name:x.next_stop,eta_min:x.eta_min}:Z,progress:x.progress,stops:st,trip_id:x.trip&&x.trip.trip_id,
post_url:'/api/driver.php',sos:{tel:x.sos_tel||(dv.sos||{}).tel},maps_url:x.maps_url};
return v;}
function more(root,dt,act){var c=D(),n=A(dt.nav),m;if(!n.length)return;
F(dt.more,function(g){var l=D('todo');
F(g.items,function(o){P(l,E('a','todo__row is-info',[S('todo__n',o.icon||'•',1),S('todo__t',pk(o,'label')),S('todo__go','›',1)],{href:o.href||'#'}));});
P(c,pk(g,'group')&&E('h3','h',pk(g,'group')),l);});
m=K.sheet(t('more'),c);P(root,K.nav(n,act||n[0].key,function(){m.open();}));}
function cta(dt){return dt.sell!==false&&E('a','cta',t('sell'),{href:SB});}
rg('agent',function(root,dt){var p=D('page'),u=dt.user||{},wl=dt.wallet,tl=D('tiles'),TN='saffron blue green violet'.split(' '),c=D('card');
P(p,head(t('hey'),u.name,J([u.code,u.role_label]),u.initials,wl&&E(wl.href?'a':'div','wallet',D('wallet__row',[D(0,[S('wallet__label',wl.l),S('wallet__big',wl.big),S('wallet__label',wl.sub||K.npr(wl.np))]),
wl.rb?h('div',{style:'text-align:right'},[S('wallet__label',wl.rl),S('wallet__big',wl.rb)]):Z]),{href:wl.href||Z,'data-k':wl.k})));
P(p,F(dt.tiles,function(b,i){b.tone=b.tone||TN[i];P(tl,K.tile(b));},4)&&tl,H2(t('buses')),c);
P(c,!F(dt.buses,function(b){P(c,E(b.href?'a':'div','bus',[D(0,[S('bus__t',b.from+' → '+b.to),S('bus__s',b.s),b.late&&S('bus__s',b.late)]),S('bus__badge is-'+b.state,t(b.state))],{href:b.href||Z}));})&&K.empty('🚌',t('nobus')));
P(root,p);more(root,dt,'home');});
rg('admin',function(root,dt){var p=D('page'),u=dt.user||{},kp=D('kpis'),sr=dt.search,i,e,c=D('todo'),o,l=K.lang(),dl,td=(dt.raw||{}).today||{};
try{var dd=new Date(td.date?td.date+'T12:00:00+05:30':dt.now||Date.now());dl=dd.toLocaleDateString(l+(l==='ne'?'-NP':'-IN'),{weekday:'long',day:'numeric',month:'long',timeZone:'Asia/Kolkata'});if(l==='ne'&&!/[\u0900-\u097F]/.test(dl)){var ist=new Date(dd.getTime()+198e5);dl='आइत सोम मंगल बुध बिही शुक्र शनि'.split(' ')[ist.getUTCDay()]+'बार, '+String(ist.getUTCDate()).replace(/\d/g,function(c){return '०१२३४५६७८९'.charAt(+c);})+' '+'जनवरी फेब्रुअरी मार्च अप्रिल मे जुन जुलाई अगस्ट सेप्टेम्बर अक्टोबर नोभेम्बर डिसेम्बर'.split(' ')[ist.getUTCMonth()];}}catch(z){dl='';}
P(p,head(dl,t('today'),u.name,u.initials));
P(p,F(dt.kpis,function(o){var e=K.kpi(o),q=e.querySelector('.sj-kpi__v'),v=o.format==='money'&&Math.abs(+o.value)>=1e5&&+o.value;
if(v)q.textContent='₹'+Math.round(v/(v>=1e7?1e6:1e4))/10+(v>=1e7?'Cr':'L');if(o.nil)q.textContent='—';P(kp,e);},4)&&kp);
i=F(dt.todo,function(o,i){P(c,K.todoRow(o,i));});
P(p,H2(t('todo')+(i?' ('+N(i)+')':'')),i?c:K.empty('✅',t('done')),cta(dt));
if(sr){o=pk(sr,'placeholder')||t('find');e=h('input',{id:'sjQ',type:'search',name:sr.param||'q',placeholder:o,autocomplete:'off'});
c=E('form','search',[E('label','sr',o,{'for':'sjQ'}),e,h('button',{type:'submit','aria-label':t('find')},'🔍')],{role:'search',method:'get',action:/^(\/(?!\/)|https?:)/.test(sr.action)?sr.action:'#'});
c.onsubmit=function(v){if(dt.mock||!e.value.trim()){v.preventDefault();if(dt.mock)TO(t('demo'));e.focus();}};
P(p,H2(t('find')),c);}
P(root,p);more(root,dt);});
rg('guest',function(root){P(root,D('page',[K.empty('🔒',t('nol')),E('a','cta',t('login'),{href:AD+'login.php'})]));});
rg('x',function(root,v){P(root,D('page',v.e?[K.empty('⚠️',t('error')),K.btn(t('retry'),v.e)]:K.skel(4)));});
K.register=function(r,f){REG[r]=1;rg(r,f);};REG.agent=REG.admin=REG.guest=1;
function home(el,raw){raw=raw||w.SJ_HOME;if(!el||!raw)return;K.data=raw;
var v=adapt(raw),r=el.getAttribute('data-role')||raw.sj_role||'admin',s,u,sc,L={lang:v.lang};
r=v.guest?'guest':/^(quick|driver)$/.test(r)?r:v.admin?'admin':'agent';
function no(){L.e=function(){home(el,raw);};K.mount(el,'x',L);}
if(REG[r])return K.mount(el,r,v);
s=d.querySelector('script[src*="42-sajilo-staff.js"]');u=s&&s.src.replace('42-sajilo-staff.js','42-sajilo-'+r+'.js');
K.mount(el,'x',L);if(!u)return no();
sc=d.createElement('script');sc.src=u;sc.defer=true;sc.onload=function(){if(REG[r])K.mount(el,r,v);else no();};sc.onerror=no;(d.head||d.body).appendChild(sc);}
K.adapt=adapt;K.home=home;K.u={tb:tb,E:E,D:D,S:S,B:B,P:P,A:A,F:F,J:J,T12:T12,head:head,H2:H2,chip:chip,fld:fld,msg:msg,post:post,ist:ist};
function boot(){var el=d.getElementById('sjHome');if(el&&w.SJ_HOME)home(el,w.SJ_HOME);}
if(d.readyState==='loading')d.addEventListener('DOMContentLoaded',boot);else boot();
}(window,document));
