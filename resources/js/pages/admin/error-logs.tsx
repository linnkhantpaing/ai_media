import {Head} from '@inertiajs/react';
import {useEffect,useRef,useState} from 'react';
import AppLayout from '@/layouts/app-layout';
import {StudioIcon,type IconName} from '@/components/studio-icon';
import {mediaApi} from '@/lib/media-api';
import {useDisplayDate} from '@/lib/platform-display';
import {useToast} from '@/lib/toast';
import {useErrorLogText} from '@/lib/error-logs-i18n';
import type {LogEntry,LogLevel,LogLevelFilter,LogPage} from '@/types/error-logs';
import '../../../css/worker-health.css';
import '../../../css/error-logs.css';

const levelIcon:Record<LogLevel,IconName>={emergency:'circle-x',alert:'circle-x',critical:'circle-x',error:'circle-x',warning:'alert',notice:'info',info:'info',debug:'info'};
const tone=(level:LogLevel)=>['emergency','alert','critical','error'].includes(level)?'bad':level==='warning'?'warn':'info';
const levels:LogLevelFilter[]=['errors','warnings','all','info'];

export default function ErrorLogs({initial,endpoint}:{initial:LogPage;endpoint:string}){
 const {t}=useErrorLogText();const toast=useToast();const displayDate=useDisplayDate();
 const [data,setData]=useState(initial),[busy,setBusy]=useState(false),[live,setLive]=useState(false);
 const [filters,setFilters]=useState(initial.filters),[search,setSearch]=useState(initial.filters.q);
 const [open,setOpen]=useState<string|null>(null),[copied,setCopied]=useState('');
 const mounted=useRef(true),request=useRef(0),[,setNow]=useState(0);
 useEffect(()=>{mounted.current=true;return()=>{mounted.current=false;};},[]);

 async function load(next=filters,foreground=true){
  const id=++request.current;if(foreground)setBusy(true);
  const query=new URLSearchParams({level:next.level,page:String(next.page),...(next.source?{source:next.source}:{}),...(next.q?{q:next.q}:{})});
  try{const result=await mediaApi<LogPage>(endpoint+'?'+query,'GET');if(!mounted.current||id!==request.current)return;setData(result);setFilters(result.filters);
   window.history.replaceState(window.history.state,'',endpoint+'?'+query);}
  catch{if(foreground)toast.error(t('error'));}
  finally{if(mounted.current&&id===request.current)setBusy(false);}
 }
 const change=(patch:Partial<LogPage['filters']>)=>{const next={...filters,page:1,...patch};setFilters(next);setOpen(null);void load(next);};
 // Search as the admin types (after a short pause).
 useEffect(()=>{if(search===filters.q)return;const timer=setTimeout(()=>change({q:search.trim()}),400);return()=>clearTimeout(timer);},[search]);
 // Live: reload page 1 every 10 s while the tab is visible; relative times tick every 15 s.
 useEffect(()=>{const clock=setInterval(()=>setNow(value=>value+1),15000);if(!live)return()=>clearInterval(clock);
  const poll=setInterval(()=>{if(!document.hidden&&filters.page===1)void load(filters,false);},10000);return()=>{clearInterval(poll);clearInterval(clock);};},[live,filters]);

 const ago=(iso:string|null)=>{if(!iso)return '—';const s=Math.max(0,Math.round((Date.now()-Date.parse(iso))/1000));if(s<10)return t('justNow');return (s<60?s+' '+t('sec'):s<3600?Math.floor(s/60)+' '+t('min'):s<86400?Math.floor(s/3600)+' '+t('hr'):Math.floor(s/86400)+' '+t('day'))+' '+t('ago');};
 const size=(bytes:number)=>bytes<1024?bytes+' B':bytes<1048576?(bytes/1024).toFixed(1)+' KB':(bytes/1048576).toFixed(1)+' MB';
 async function copy(entry:LogEntry){
  const text=[(entry.time?displayDate(entry.time,true)+' ':'')+entry.level.toUpperCase()+': '+entry.message,entry.context?t('context')+':\n'+entry.context:'',entry.trace?t('trace')+':\n'+entry.trace:''].filter(Boolean).join('\n\n');
  try{await navigator.clipboard.writeText(text);setCopied(entry.id);setTimeout(()=>mounted.current&&setCopied(''),1800);}catch{toast.error(t('error'));}
 }
 const source=data.source,summary=data.summary,page=data.pagination;

 return <AppLayout area="admin" frame="preferences" adminPage="errorLogs" breadcrumbLabel={t('title')}><Head title={t('title')}/><section className="wh-page el-page">
  <header className="wh-page-header"><div className="wh-heading"><span className="wh-title-icon"><StudioIcon name="file"/></span><div><h1>{t('title')}</h1><p>{t('subtitle')}</p></div></div>
   <div className="wh-header-actions"><button type="button" className={'media-button el-live'+(live?' is-on':'')} aria-pressed={live} onClick={()=>setLive(value=>!value)}><i/>{t('auto')}</button><button type="button" className="media-button primary" disabled={busy} onClick={()=>void load()}><StudioIcon name={busy?'loader':'refresh'}/>{t('refresh')}</button></div></header>

  <div className="wh-summary">
   <button type="button" className="wh-stat tone-error el-stat-button" onClick={()=>change({level:'errors',q:''})}><span className="wh-stat-icon"><StudioIcon name="circle-x"/></span><div><small>{t('errors24')}</small><strong>{summary.errors}</strong><p>{t('errorsHint')}</p></div></button>
   <button type="button" className="wh-stat tone-warning el-stat-button" onClick={()=>change({level:'warnings',q:''})}><span className="wh-stat-icon"><StudioIcon name="alert"/></span><div><small>{t('warnings24')}</small><strong>{summary.warnings}</strong><p>{t('warningsHint')}</p></div></button>
   <article className="wh-stat tone-info"><span className="wh-stat-icon"><StudioIcon name="clock"/></span><div><small>{t('lastError')}</small><strong>{summary.last_error?ago(summary.last_error):t('none')}</strong><p>{summary.last_error?displayDate(summary.last_error,true):t('noErrorHint')}</p></div></article>
   <article className="wh-stat"><span className="wh-stat-icon"><StudioIcon name="database"/></span><div><small>{t('logFile')}</small><strong>{source?size(source.bytes):'—'}</strong><p className="el-stat-path" title={source?.path}>{source?.path??'—'}</p></div></article>
  </div>

  {summary.top.length>0&&<section className="el-top"><h2><StudioIcon name="activity"/>{t('top')}</h2><ul>{summary.top.map(group=><li key={group.message+group.level} className={'is-'+(group.level==='error'?'bad':'warn')}>
   <b>{group.count}×</b><span title={group.message}>{group.message}</span><small>{ago(group.last)}</small><button type="button" className="el-link" onClick={()=>{setSearch(group.message.slice(0,80));change({level:'all',q:group.message.slice(0,80)});}}>{t('showThese')}<StudioIcon name="arrow"/></button></li>)}</ul></section>}

  <section className="el-panel" aria-busy={busy}>
   <div className="el-toolbar">
    <label className="el-search"><StudioIcon name="search"/><input type="search" value={search} placeholder={t('search')} onChange={event=>setSearch(event.target.value)}/>{search&&<button type="button" aria-label={t('clear')} onClick={()=>{setSearch('');change({q:''});}}><StudioIcon name="close"/></button>}</label>
    <label className="el-select"><span>{t('source')}</span><select value={source?.key??''} onChange={event=>change({source:event.target.value||null})}>{data.sources.map(item=><option key={item.key} value={item.key}>{item.name} · {size(item.bytes)}</option>)}</select></label>
    <nav className="el-levels" aria-label={t('level')}>{levels.map(level=><button type="button" key={level} aria-pressed={filters.level===level} className={filters.level===level?'is-active':''} onClick={()=>change({level})}>{t('lv_'+level)}</button>)}</nav>
   </div>
   {data.truncated&&<p className="el-note"><StudioIcon name="info"/>{t('truncated')} ({size(data.scanned_bytes)}).</p>}
   {data.sources.length===0?<p className="el-empty"><StudioIcon name="file"/>{t('noSources')}</p>:source&&!source.readable?<p className="el-empty is-bad"><StudioIcon name="alert"/>{t('unreadable')}</p>:
    data.entries.length===0?<p className="el-empty"><StudioIcon name={filters.level==='errors'&&!filters.q?'check':'search'}/>{filters.level==='errors'&&!filters.q?t('emptyGood'):t('empty')}</p>:
    <ul className="el-list">{data.entries.map(entry=>{const expanded=open===entry.id,hasMore=!!(entry.context||entry.trace);return <li key={entry.id} className={'el-entry is-'+tone(entry.level)+(expanded?' is-open':'')}>
     <button type="button" className="el-entry-head" aria-expanded={expanded} onClick={()=>setOpen(expanded?null:entry.id)}>
      <span className={'el-pill is-'+tone(entry.level)}><StudioIcon name={levelIcon[entry.level]}/>{entry.level}</span>
      <span className="el-message">{entry.message||'—'}</span>
      <time title={entry.time?displayDate(entry.time,true):undefined}>{entry.time?ago(entry.time):''}</time>
      {hasMore&&<StudioIcon name="chevron" className="el-chevron"/>}
     </button>
     {(entry.reason||Object.keys(entry.refs).length>0)&&<div className="el-refs">{entry.reason&&<span className="el-reason" title={entry.reason}>{entry.reason}</span>}{Object.entries(entry.refs).map(([key,value])=>['run','project','preview'].includes(key)?<button type="button" key={key} title={t('traceJob')} onClick={()=>{setSearch(value);change({level:'all',q:value});}}><b>{t(key)}</b>{value.length>13?value.slice(0,8)+'…':value}<StudioIcon name="filter"/></button>:<span key={key}><b>{t(key)}</b>{value}</span>)}</div>}
     {expanded&&<div className="el-detail">
      <p className="el-time">{entry.time?displayDate(entry.time,true):''}{entry.channel?' · '+entry.channel:''}</p>
      <pre className="el-full">{entry.message}</pre>
      {entry.context&&<><h3>{t('context')}</h3><pre>{entry.context}</pre></>}
      {entry.trace&&<><h3>{t('trace')}</h3><pre className="el-trace">{entry.trace}</pre></>}
      <footer><small>{t('copyHint')}</small><button type="button" className="media-button" onClick={()=>void copy(entry)}><StudioIcon name={copied===entry.id?'check':'copy'}/>{t(copied===entry.id?'copied':'copy')}</button></footer>
     </div>}
    </li>;})}</ul>}
   <footer className="el-pages"><small>{page.total} {t('entries')}</small>{page.pages>1&&<div><button type="button" className="media-button" disabled={busy||page.page<=1} onClick={()=>change({page:page.page-1})}><StudioIcon name="back"/>{t('previous')}</button><strong>{page.page} / {page.pages}</strong><button type="button" className="media-button" disabled={busy||page.page>=page.pages} onClick={()=>change({page:page.page+1})}>{t('next')}<StudioIcon name="arrow"/></button></div>}</footer>
  </section>
  <p className="el-foot"><StudioIcon name="info"/>{t('extraHint')}</p>
 </section></AppLayout>;
}
