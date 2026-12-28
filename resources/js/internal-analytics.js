let lastPath=null;
function meta(name){return document.querySelector('meta[name="'+name+'"]')?.content||'';}
function record(metric,dimension){
    const token=meta('csrf-token');
    if(!token||!meta('internal-analytics-enabled')||!dimension)return;
    void fetch('/analytics/internal',{method:'POST',credentials:'same-origin',cache:'no-store',referrerPolicy:'no-referrer',keepalive:true,headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':token,'X-Internal-Analytics-Token':meta('internal-analytics-token')},body:JSON.stringify({metric,dimension})}).catch(()=>{});
}
export function syncInternalAnalytics(force=false){
    if(document.prerendering||document.hidden)return;
    const group=meta('internal-analytics-page');
    if(!group){lastPath=null;return;}
    if(!force&&lastPath===location.pathname)return;
    lastPath=location.pathname;
    record('page_view',group);
}
export function initInternalAnalytics(){
    syncInternalAnalytics();
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)syncInternalAnalytics();});
    window.addEventListener('pageshow',event=>{if(event.persisted&&!document.querySelector('.header-balance'))syncInternalAnalytics(true);});
    const click=event=>{
        if(!event.isTrusted||event.defaultPrevented||event.type==='auxclick'&&event.button!==1)return;
        const link=event.target.closest('a[data-analytics-link-id]');
        if(!link||!link.dataset.analyticsLinkId||!/^https:\/\//i.test(link.href))return;
        try{const host=new URL(link.href).hostname;if(host!=='shopee.vn'&&!host.endsWith('.shopee.vn'))return;}catch{return;}
        record('affiliate_click',link.classList.contains('recent-link-title')?'history':'converter');
    };
    document.addEventListener('click',click);
    document.addEventListener('auxclick',click);
}
