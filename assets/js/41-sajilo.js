/* SHGSajilo kit (ES5) - docs/ui/DESIGN-SYSTEM.md */
(function(w,d){'use strict';if(w.SHGSajilo)return;
var T={},KS='retry demo close more empty error seats_free today tomorrow date vs_yday view step free picked booked ladies sos sos_again call loading'.split(' ');
function tb(l,v){var a=v.split('|'),i;T[l]={};for(i=0;i<KS.length;i++)if(a[i])T[l][KS[i]]=a[i];}
tb('ne','फेरि प्रयास|Demo — केही पठाइएन|बन्द|थप|केही छैन|केही गडबड भयो|सिट खाली|आज|भोलि|मिति|हिजोभन्दा|हेर्ने||खाली|छानिएको|बुक भइसक्यो|महिला|SOS — तुरुन्त मद्दत|पक्का? फेरि थिच्नुहोस्|कल|लोड हुँदैछ');
tb('hi','फिर कोशिश करें||बंद|और|कुछ नहीं|कुछ गड़बड़ हुई|सीट खाली||कल|तारीख|कल से|देखें||||बुक|||पक्का? फिर दबाएँ|कॉल|');
tb('en','Try again|Demo — nothing sent|Close|More|Nothing yet|Something went wrong|seats free|Today|Tomorrow|Date|vs yesterday|View|Step|Free|Picked|Booked|Ladies|SOS — help now|Sure? Press again|Call|Loading');
var R={},K={data:null},tE=null,tT=0,seq=0,HID='aria-hidden';
function norm(l){l=String(l||'').toLowerCase().slice(0,2);return l==='gu'?'en':/^(ne|hi|en)$/.test(l)?l:'';}
function lang(){var m=/(?:^|;\s*)shg_lang=([^;]+)/.exec(d.cookie||'');return norm((K.data||w.SJ_HOME||{}).lang)||norm(m&&m[1])||norm(d.documentElement.lang)||'ne';}
function t(k){var l=lang();return(T[l]&&T[l][k])||T.ne[k]||T.en[k]||k;}
function add(x){var l,k;for(l in x){T[l]=T[l]||{};for(k in x[l])T[l][k]=x[l][k];}}
function pick(o,k){return o?(o[k+'_'+lang()]||o[k+'_ne']||o[k+'_en']||o[k]||''):'';}
function kids(e,c){var i;if(c==null||c===false)return;if(c instanceof Array){for(i=0;i<c.length;i++)kids(e,c[i]);return;}e.appendChild(c.nodeType?c:d.createTextNode(String(c)));}
function h(tag,a,c){var e=d.createElement(tag),k,v,x;for(k in a||{}){v=a[k];if(v==null||v===false||k==='html')continue;
if(k==='class')e.className=v;else if(k==='text')e.textContent=String(v);else if(k==='on'){for(x in v)e.addEventListener(x,v[x]);}
else e.setAttribute(k,k==='href'&&/^\s*(javascript|data|vbscript):/i.test(v)?'#':v===true?'':String(v));}
kids(e,c);return e;}
function D(c,x){return h('div',{'class':c},x);}
function host(x){return(K.root||d.body).appendChild(x);}
function clr(e){while(e.firstChild)e.removeChild(e.firstChild);}
function S(c,x,hide){var a={'class':c};if(hide)a[HID]='true';return h('span',a,x);}
function grp(n){var s=String(Math.round(Math.abs(+n||0))),l=s.slice(-3),r=s.slice(0,-3);return r?r.replace(/\B(?=(\d{2})+(?!\d))/g,',')+','+l:l;}
function num(n){return(+n<0?'-':'')+grp(n);}
function money(n){return(+n<0?'-':'')+'₹'+grp(n);}
function npr(n){var c=(K.data||w.SJ_HOME||{}).currency,f=w.FACTS||{};return'≈ NPR '+grp((+n||0)*(+(c&&c.npr_per_inr)||+f.npr||1.6));}
function B(c,l,f){return h('button',{type:'button','class':c,on:f?{click:f}:null},l);}
function cta(l,f){return B('sj-cta',l,f);}
function btn(l,f){return B('sj-btn',l,f);}
function tile(o){var b=!!o.onClick,s=pick(o,'sub');return h(b?'button':'a',{'class':'sj-tile sj-tile--'+(o.tone||'blue'),href:b?null:o.href||'#',type:b?'button':null,on:b?{click:o.onClick}:null},
[S('sj-tile__ic',o.icon,1),S('sj-tile__t',pick(o,'label')),s?S('sj-tile__s',s):null]);}
function nav(it,act,onMore){var n=h('nav',{'class':'sj-nav','aria-label':'Menu'}),i,o,on,m;
for(i=0;i<(it||[]).length&&i<4;i++){o=it[i];on=o.key===act;m=o.key==='more'||o.href==='#more';
n.appendChild(h(m?'button':'a',{'class':'sj-nav__item'+(on?' is-on':''),href:m?null:o.href||'#',type:m?'button':null,'aria-current':on?'page':null,on:m&&onMore?{click:onMore}:null},[S('sj-nav__ic',o.icon,1),S('sj-nav__l',pick(o,'label'))]));}
return n;}
function sheet(ti,co){var id='sjSh'+(++seq),back,card,root,x=B('sj-btn','✕',close);
function fs(){return card.querySelectorAll('a[href],button:not([disabled]),input,select,textarea');}
function key(e){var f=fs(),a=f[0],z=f[f.length-1];if(e.key==='Escape'||e.key==='Esc'){e.preventDefault();close();}
else if(e.key==='Tab'&&a&&(e.shiftKey?d.activeElement===a:d.activeElement===z)){e.preventDefault();(e.shiftKey?z:a).focus();}}
function close(){root.className='sj-sheet';root.setAttribute(HID,'true');d.removeEventListener('keydown',key,true);if(back&&back.focus)back.focus();}
x.setAttribute('aria-label',t('close'));
card=h('div',{'class':'sj-sheet__card',role:'dialog','aria-modal':'true','aria-labelledby':id},[D('sj-row',[h('h2',{id:id},ti),x]),co]);
root=h('div',{'class':'sj-sheet','aria-hidden':'true'},[h('div',{'class':'sj-sheet__bg',on:{click:close}}),card]);
host(root);
return{el:root,close:close,open:function(){back=d.activeElement;root.className='sj-sheet is-open';root.removeAttribute(HID);d.addEventListener('keydown',key,true);var f=fs();if(f[0])f[0].focus();}};}
function toast(m){if(!tE||!tE.parentNode){tE=host(h('div',{'class':'sj-toast',role:'status','aria-live':'polite'}));}
tE.textContent=String(m);tE.className='sj-toast is-on';clearTimeout(tT);tT=setTimeout(function(){tE.className='sj-toast';},2800);}
function skel(n){var b=h('div',{'aria-busy':'true','aria-label':t('loading')}),i;for(i=0;i<(n||3);i++)b.appendChild(h('div',{'class':'sj-skel',style:'width:'+(90-i%3*18)+'%'}));return b;}
function empty(ic,x){return D('sj-empty',[S('sj-empty__ic',ic||'🙌',1),h('p',null,x||t('empty'))]);}
function kpi(o){var v=+o.value||0,f=o.format,p=+o.prev,c='is-flat',q,dd=pick(o,'note');
if(o.prev!=null&&p>0){q=Math.round((v-p)/p*100);c=q>0?'is-up':q<0?'is-down':c;dd=[S('',q>0?'▲ ':q<0?'▼ ':'',1),(q>0?'+':'')+q+'% '+t('vs_yday')];}
return D('sj-kpi',[S('sj-kpi__l',pick(o,'label')),S('sj-kpi__v',f==='money'?money(v):f==='ratio'?num(v)+' / '+num(o.of):num(v)),dd?S('sj-kpi__d '+c,dd):null]);}
function todoRow(o,i){var s=pick(o,'sub');return h(o.href?'a':'div',{'class':'sj-todo__row is-'+(o.tone==='warn'?'warn':'info'),href:o.href||null},
[S('sj-todo__n',String((i||0)+1),1),h('span',null,[S('sj-todo__t',pick(o,'text')),s?S('sj-todo__s',s):null]),o.href?S('sj-todo__go',t('view')+' ›',1):null]);}
function seatGrid(seats,cols,cb){var g=h('div',{'class':'sj-seats',role:'group','aria-label':t('seats_free'),style:'--sj-cols:'+(+cols||4)}),i;
function picked(){var o=[],q=g.querySelectorAll('[aria-pressed="true"]'),j;for(j=0;j<q.length;j++)o.push(q[j].sjSeat);return o;}
function mk(s){var bk=s.state!=='free',b=h('button',{type:'button','class':'sj-seat '+(bk?'is-booked':'is-free')+(s.ladies?' is-ladies':''),disabled:bk,'aria-pressed':bk?null:'false','data-no':s.no,
'aria-label':s.no+(s.ladies?' · '+t('ladies'):'')+' · '+t(bk?'booked':'free')},s.no);
if(!bk)b.addEventListener('click',function(){var on=b.getAttribute('aria-pressed')!=='true';b.setAttribute('aria-pressed',String(on));b.classList.toggle('is-picked',on);b.classList.toggle('is-free',!on);cb&&cb(picked());});
b.sjSeat=s;return b;}
for(i=0;i<(seats||[]).length;i++)g.appendChild(seats[i]?mk(seats[i]):S('sj-seat is-gap','',1));
function lg(c,k){return h('span',null,[h('i',{'class':'sj-seat '+c,'aria-hidden':'true'}),t(k)]);}
return{el:g,legend:D('sj-legend',[lg('is-free','free'),lg('is-picked','picked'),lg('is-booked','booked'),lg('is-ladies','ladies')]),picked:picked};}
function steps(n,c){var s=D('sj-steps',S('sj-sr',t('step')+' '+c+'/'+n)),i;
for(i=1;i<=n;i++)s.appendChild(S('sj-step'+(i<c?' is-done':i===c?' is-on':''),'',1));return s;}
function sos(o){var lb=o.label||'🆘 '+t('sos'),T0=0,b,wr,tel=String(o.tel||'').replace(/[^\d+]/g,'');
function off(){b.classList.remove('is-armed');b.textContent=lb;}
b=B('sj-sos',lb,function(){clearTimeout(T0);if(!b.classList.contains('is-armed')){b.classList.add('is-armed');b.textContent=t('sos_again');T0=setTimeout(off,4000);return;}off();o.onFire&&o.onFire();});
b.setAttribute('aria-live','assertive');wr=h('div',null,b);
if(tel)wr.appendChild(h('a',{'class':'sj-btn',href:'tel:'+tel,style:'width:100%;margin-top:8px'},'📞 '+t('call')));return wr;}
function register(r,fn){R[r]=fn;}
function mount(E,r,dt){if(!E)return;K.data=dt||w.SJ_HOME||{};K.root=E;tE=null;
E.classList.add('sj');E.setAttribute('lang',lang());
clr(E);
try{if(!R[r])throw Error('no renderer '+r);R[r](E,K.data,K);}
catch(e){w.console&&console.error(e);clr(E);
E.appendChild(D('sj-page',[empty('⚠️',t('error')),btn(t('retry'),function(){mount(E,r,dt);})]));}}
var F=[h,t,add,lang,pick,money,npr,num,tile,cta,btn,nav,sheet,toast,skel,empty,kpi,todoRow,seatGrid,steps,sos,register,mount];
'h t add lang pick money npr num tile cta btn nav sheet toast skel empty kpi todoRow seatGrid steps sos register mount'.split(' ').forEach(function(n,j){K[n]=F[j];});w.SHGSajilo=K;
}(window,document));

/* ==== customer home (sj-cust) ==== */
(function(w,d){'use strict';var B=w.SHG_BOOT,K=w.SHGSajilo,E=d.getElementById('sjCust'),L=[],h,t;
if(!(B&&B.settings&&B.settings.sajilo_ui_on===true&&E&&K)||B.door==='staff'||B.staff)return;h=K.h;t=K.t;
function tb(l,v){var a=v.split('|'),o={},k='next left seats book s1 s3 off mine offl none all'.split(' '),i;for(i=0;i<k.length;i++)o['c_'+k[i]]=a[i];var x={};x[l]=o;K.add(x);}
tb('ne','अर्को बस|बाँकी|सिट हेर्नुहोस्|टिकट बुक गर्नुहोस्|कहाँबाट-कहाँसम्म|सिट र पैसा|अफर|मेरा टिकट|Offline मा पनि खुल्छ|अहिले कुनै टिकट छैन|सबै टिकट');
tb('hi','अगली बस|बाकी|सीट देखें|टिकट बुक करें|कहाँ से-कहाँ तक|सीट और भुगतान|ऑफ़र|मेरे टिकट|Offline भी खुलता है|अभी कोई टिकट नहीं|सभी टिकट');
tb('en','Next bus|left|See seats|Book a ticket|From - To|Seat & pay|Offers|My tickets|Opens offline too|No tickets yet|All tickets');
/* the one-tap steps: the same words as 43-onetap.js, which adds them only after this card's first drawing */
K.add({ne:{c_o1:'नाम · Name',c_o2:'मोबाइल · Mobile',c_o3:'⚡ एक ट्याप · One tap'},hi:{c_o1:'नाम · Name',c_o2:'मोबाइल · Mobile',c_o3:'⚡ एक टैप · One tap'},en:{c_o1:'Name',c_o2:'Mobile',c_o3:'⚡ One tap'}});
function fn(n){return typeof w[n]==='function'?w[n]:null;}
function db(){return typeof DB!=='undefined'&&DB?DB:{};}
function ist(){var n=new Date();return new Date(n.getTime()+(n.getTimezoneOffset()+330)*6e4);}
function p2(n){return(n<10?'0':'')+n;}
function iso(x){return x.getFullYear()+'-'+p2(x.getMonth()+1)+'-'+p2(x.getDate());}
function rt(id){var r=db().routes,i;if(!(r&&r.length))try{r=fn('seedRoutes')?w.seedRoutes():[];}catch(e){r=[];}
for(i=0;i<r.length;i++)if(r[i]&&r[i].id===id)return r[i];return null;}
function left(x){var m=Math.max(0,Math.round((x-ist())/6e4));return Math.floor(m/60)+'h '+m%60+'m '+t('c_left');}
function go(dir,dt){if(fn('shgOneTapLand')&&w.shgOneTapLand(dir,dt))return;var s=d.getElementById('smartBook'),on=d.documentElement.classList.contains('sb-on'),b;
if(dir){b=s&&s.querySelector('.sb-dir-b[data-dir="'+dir+'"]');if(on&&b&&!b.classList.contains('on'))b.click();
if(fn('setSearchDir'))try{w.setSearchDir(dir==='toIndia'?'back':'go');}catch(e){}}
if(fn('scrollHomeTarget'))w.scrollHomeTarget('smartBook');
setTimeout(function(){var f=d.querySelector(on?'#smartBook .sb-dir-b.on':'#search-anchor button');if(f)try{f.focus({preventScroll:true});}catch(e){}},700);}
function row(a,s,end,href){return h(href?'a':'div',{'class':'sj-bus',href:href||null},[h('span',{style:'flex:1;min-width:0'},[h('b',{'class':'sj-bus__t'},a)].concat(s)),end]);}
/* p2d (16 Dec 2026): drawn in the first frame (includes/firstpaint.php) the app's route list is not in yet - the times come from the routine in the page */
function er(dir){var a=(w.SHG_ROUTINE&&w.SHG_ROUTINE.departures)||[],i;for(i=0;i<a.length;i++)if(a[i].depTime&&!!a[i].toNepal===(dir==='toNepal'))return a[i];return null;}
function bus(id,dir,fare,c){var r=rt(id),F=w.FACTS||B.facts||{},g=(F.fares&&F.fares.go)||[],e=r?null:er(dir),hm=r&&r.active!==false?r.depTime:e?e.depTime:id==='r2'&&g[0]?g[0].time:'',n=ist(),x,p,s;
if(!/^\d{1,2}:\d\d/.test(hm||''))return;p=hm.split(':');x=new Date(n.getFullYear(),n.getMonth(),n.getDate(),+p[0],+p[1]);if(x<=n)x=new Date(x.getTime()+864e5);
s=h('span',{'class':'sj-bus__s'},left(x));L.push([s,x]);
c.appendChild(row(r?r.from+' → '+r.to:e?e.from+' → '+e.to:'Surat → Rupaidiha',[h('span',{'class':'sj-bus__s'},t(iso(x)===iso(n)?'today':'tomorrow')+' '+hm+(fare?' · '+K.money(fare)+'+ ('+K.npr(fare)+')':'')),s],K.btn(t('c_seats'),function(){go(dir,iso(x));})));}
function up(b){return b.date>=iso(ist())&&!/cancel|reject/.test(b.status||'');}
function bp(x){return String(x||'').split(/\s+[·@[]/)[0].trim();}
function dg(x){return String(x||'').replace(/\D/g,'');}
function render(R){var P=h('div',{'class':'sj-page',style:'min-height:0;padding:12px 16px 8px'}),F=w.FACTS||B.facts||{},rg=(F.fares&&F.fares.range)||{},c=h('div',{'class':'sj-card'}),o=B.offers||[],a,u,i,k=K.lang()==='ne'?'१२३':'123';
L=[];bus('r2','toNepal',rg.go&&rg.go.min,c);bus('r7','toIndia',rg.back&&rg.back.min,c);
if(c.firstChild)P.appendChild(h('section',null,[h('h2',{'class':'sj-h'},'🚌 '+t('c_next')),c]));
P.appendChild(h('ol',{'class':'sj-todo',style:'margin:0;list-style:none'},(fn('shgOneTapLand')||(w.SHG_FP&&w.SHG_FP.wait&&!/^(false|0)$/.test(B.settings.onetap_cust_on))?['c_o1','c_o2','c_o3']:['c_s1','date','c_s3']).map(function(s,j){return h('li',{'class':'sj-todo__row is-info'},[h('span',{'class':'sj-todo__n','aria-hidden':'true'},k.charAt(j)),h('b',{'class':'sj-todo__t'},t(s))]);})));
a=K.cta('🎫 '+t('c_book'),function(){go('');});P.appendChild(a);
if(o.length){c=h('div',{'class':'sj-card'});for(i=0;i<o.length;i++)c.appendChild(row(o[i].title||o[i].code,h('span',{'class':'sj-bus__s'},o[i].code+(o[i].until?' · '+o[i].until:'')),h('span',{'class':'sj-bus__badge is-open'},'−'+(o[i].type==='percent'?o[i].value+'%':K.money(o[i].value)))));
P.appendChild(h('section',null,[h('h2',{'class':'sj-h'},'🏷 '+t('c_off')),c]));}
a=db().bookings;if(!(a&&a.length))try{a=JSON.parse(localStorage.getItem('shg:bookings')||'[]');}catch(e){a=[];}
/* same scope as #/my (08-signin renderMyBookings): signed in = only this phone's tickets */
var me=typeof USER!=='undefined'&&USER&&USER.phone?dg(USER.phone):'';
a=(a instanceof Array?a:[]).filter(function(b){return b&&b.id&&(!me||dg(b.contact&&b.contact.phone)===me);}).sort(function(p,q){return(q.createdAt||0)-(p.createdAt||0);});
u=a.filter(up);a=(u.length?u:a).slice(0,2);c=h('div',{'class':'sj-card'});
for(i=0;i<a.length;i++){u=rt(a[i].routeId)||{};c.appendChild(row(a[i].id,h('span',{'class':'sj-bus__s'},(fn('fmtDate')?w.fmtDate(a[i].date):a[i].date)+' · '+(bp(a[i].boarding)||u.from||'')+' → '+(bp(a[i].drop)||u.to||'')),h('span',{'class':'sj-todo__go','aria-hidden':'true'},'›'),'#/ticket/'+encodeURIComponent(a[i].id)));}
P.appendChild(h('section',null,[h('h2',{'class':'sj-h'},'🎫 '+t('c_mine')),a.length?c:K.empty('🎫',t('c_none')),a.length?h('p',{'class':'sj-muted',style:'margin:6px 0'},'📶 '+t('c_offl')):null,h('a',{'class':'sj-btn',href:'#/my',style:'width:100%'},t('c_all')+' ›')]));
R.appendChild(P);}
K.register('cust',render);
function mount(){E.hidden=false;E.style.setProperty('display','block','important');E.style.setProperty('order','-9','important');
K.mount(E,'cust',{lang:typeof LANG==='string'?LANG:'',currency:{npr_per_inr:+B.npr||0}});}
w.shgSjCust=mount;mount();setTimeout(mount,2500);
w.addEventListener('shg:lang-ready',mount);
w.addEventListener('hashchange',function(){if(/^(#\/?(home)?)?$/.test(location.hash))mount();});
setInterval(function(){var i;for(i=0;i<L.length;i++){if(L[i][1]<=ist())return mount();L[i][0].textContent=left(L[i][1]);}},3e4);
}(window,document));
