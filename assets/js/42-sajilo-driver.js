/* Sajilo driver home (ES5), loaded by 42-sajilo-staff.js: docs/ui/SAJILO-CONTRACT.md s5 */
(function(w,d){'use strict';var K=w.SHGSajilo,U=K&&K.u;if(!U)return;
var h=K.h,t=K.t,pk=K.pick,N=K.num,TO=K.toast,Z=null,E=U.E,D=U.D,S=U.S,B=U.B,P=U.P,A=U.A,F=U.F,J=U.J,chip=U.chip,msg=U.msg,post=U.post,
KN=' stop_reached delay breakdown sos rest_start rest_end ';
U.tb('net nxt run told old notrip q1 q2 q3 q4',{
ne:'नेट छैन|अर्को|यात्रा चलिरहेको|अफिसलाई खबर गरियो|पुरानो screen: ?classic=1|अहिले कुनै यात्रा छैन|स्टप पुग्यो|ढिलो|बस बिग्रियो|आराम',
hi:'नेट नहीं|अगला|यात्रा चल रही|ऑफिस को खबर दी||अभी कोई यात्रा नहीं|स्टॉप पहुँचे|देरी|बस खराब|',
en:'No network|Next|Trip running|Office told|Classic: ?classic=1|No trip right now|Stop reached|Delay|Breakdown|Rest'});
K.register('driver',function(root,dt){var v=dt.driver||{},g=v.gps||{},ns=v.next_stop,p=D('page'),on=v.duty==='on',e,
pv=Math.max(0,Math.min(1,+v.progress||0)),pr=D('progress',E('div','progress__bar',Z,{role:'progressbar','aria-valuenow':Math.round(pv*100),'aria-label':pk(v,'route')||'GPS','style':'--sj-p:'+pv})),
q4=D('quick4'),arm=0,i,ok=g.ok&&g.age_s!=Z&&+g.age_s<120,
QK=A(v.quick).length?v.quick:[['stop_reached','📍','q1'],['delay','⏱️','q2'],['breakdown','🔧','q3'],['rest_start','☕','q4']].map(function(a){return{key:a[0],icon:a[1],label:t(a[2])};});
root.classList.add('sj--dark');
if(typeof ns==='string')ns={name:ns,eta_min:v.eta_min};e=Math.round(ns&&+ns.eta_min||0);
function snd(b,n){var k=v.token;try{k=k||localStorage.getItem('shgDrv:token');}catch(x){}
function fl(){TO(t('net'));if(n<3)setTimeout(function(){snd(b,n+1);},5e3*(n+1));else try{d.dispatchEvent(new CustomEvent('sj:driver-failed',{detail:b}));}catch(z){}}
post(v.post_url,b,{'X-Driver-Token':k||''}).then(function(x){if(x.j.ok)return TO('✓ '+t('told'));
if(b.kind==='sos')return snd({action:'sos',t:b.t},n);
if(x.st>499||x.st===429)fl();else TO(msg(x.j));},fl);}
function act(det,k){var b;if(dt.mock)return TO(t('demo'));
try{if(!d.dispatchEvent(new CustomEvent('sj:driver',{detail:det,cancelable:true})))return;}catch(x){}
b=k==='sos'&&!v.trip_id?{action:'sos'}:{action:'event',tripId:v.trip_id,kind:k,stop:det.stop,minutes:det.minutes};
if(!v.post_url||b.kind&&!v.trip_id||KN.indexOf(' '+k+' ')<0)return TO(t('old'));
b.t=Date.now();snd(b,0);}
F(v.stops,function(o){P(pr,S('progress__stop'+(o.done?' is-done':''),o.name));});
P(p,U.head(J([v.bus_no,v.driver_name]),pk(v,'route')||t('notrip'),Z,'🚌'),
D('strip',[S('strip__gps is-'+(ok?'ok':'bad'),'GPS '+(ok?'✓':'✗')),S('strip__speed',(v.speed_kmh!=Z?N(v.speed_kmh):'—')+' km/h'),ns&&S('strip__next',t('nxt')+': '+J([ns.name,ns.eta_min!=Z&&(e>59?(e-e%60)/60+'h ':'')+e%60+'m']))]),
A(v.stops).length&&D('card',pr),
E('div','ring'+(on?' is-on':''),t(on?'run':'notrip'),{role:'status'}));
i=F(QK,function(o){var k=o.kind||o.key,l=pk(o,'label'),L=[],c=D('chips'),m;
if(k==='stop_reached')F(v.stops,function(z){if(!z.done)L.push([z.name,{stop:z.name}]);});
if(k==='delay')F([15,30,60],function(z){L.push([z+' min',{minutes:z}]);});
if(L.length){m=K.sheet(l,c);F(L,function(z){P(c,chip(z[0],0,function(){m.close();z[1].action=o.key;act(z[1],k);}));});}
P(q4,B(0,[S('tile__ic',o.icon,1),h('span',Z,l)],function(){if(m)return m.open();
if(k==='breakdown'&&!arm){arm=setTimeout(function(){arm=0;},4000);return TO(t('sos_again'));}clearTimeout(arm);arm=0;act({action:o.key},k);}));},4);
P(p,i&&q4,K.sos({tel:(v.sos||{}).tel,onFire:function(){act({action:'sos'},'sos');}}),
/^https:\/\//.test(v.maps_url||'')&&E('a','btn','🗺️ Google Maps',{href:v.maps_url,target:'_blank',rel:'noopener',style:'width:100%;margin-top:8px'}));P(root,p);});
}(window,document));
