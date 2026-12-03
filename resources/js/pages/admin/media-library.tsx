import { Head } from '@inertiajs/react';
import { useMemo, useState, type ReactNode } from 'react';
import AppLayout from '@/layouts/app-layout';
import { StudioIcon, type IconName } from '@/components/studio-icon';
import { ConfirmDialog, SelectField } from '@/components/media-workflow';
import { mediaApi, MediaApiError } from '@/lib/media-api';
import { useLibraryAdminText } from '@/lib/library-admin-i18n';
import { useLibraryMediaText } from '@/lib/media-library-i18n';
import { useToast } from '@/lib/toast';
import '../../../css/media-library-admin.css';

type Tab = { enabled: boolean; keywords: string[]; length: string; country: string };
type Channel = { id: string; title: string; thumbnail: string | null; subscribers: number; tabs: string[]; enabled: boolean };
type Video = { source: 'youtube' | 'archive'; id: string; title: string; channel: string; channel_id: string; thumbnail: string | null; duration: number; views: number; likes: number; published_at: string | null; license: string; live: string | null; url: string };
type Pick = Video & { tab: string; label?: string | null };
type Hidden = { type: 'video' | 'channel'; id: string; title: string; reason?: string | null; by?: string | null; at?: string | null };
type Imports = { hourly_max: number; gap_seconds: number; pause_after: number; pause_minutes: number; cache_days: number; cache_gb: number };
type ImportStatus = { paused_until: string | null; downloads_this_hour: number; cache_files: number; cache_bytes: number; cache_hits: number };
type Settings = { revision: number; tabs: Record<string, Tab>; order: string[]; channels: Channel[]; picks: Pick[]; hidden: Hidden[]; imports: Imports; key_set: boolean; key_hint: string | null; updated_at: string | null };
type Usage = { quota: { used: number; limit: number; exhausted: boolean }; hit_rate: number | null; searches: Record<string, number>; sent: { key: string; title: string; count: number }[] };
type Props = { settings: Settings; usage: Usage; imports: ImportStatus; options: { tabs: string[]; lengths: string[]; countries: string[] }; endpoints: { save: string; key: string; test: string; lookup: string; imports: string; resume: string } };
type Section = 'tabs' | 'channels' | 'picks' | 'hidden' | 'downloads' | 'usage';

const SECTIONS: { key: Section; icon: IconName }[] = [{ key: 'tabs', icon: 'layers' }, { key: 'channels', icon: 'youtube' }, { key: 'picks', icon: 'star' }, { key: 'hidden', icon: 'eye-off' }, { key: 'downloads', icon: 'download' }, { key: 'usage', icon: 'chart' }];
const config = (s: Settings) => ({ tabs: s.tabs, order: s.order, channels: s.channels, picks: s.picks, hidden: s.hidden });
const clock = (seconds: number) => { const s = Math.max(0, Math.round(seconds)); const h = Math.floor(s / 3600), m = Math.floor(s / 60) % 60; return h ? h + 'h ' + m + 'm' : m + 'm'; };

export default function AdminMediaLibrary({ settings: initial, usage: initialUsage, imports: initialImports, options, endpoints }: Props) {
    const { t, lang } = useLibraryAdminText();
    const { t: ct } = useLibraryMediaText();
    const toast = useToast();
    const [saved, setSaved] = useState(initial);
    const [draft, setDraft] = useState(() => config(initial));
    const [usage, setUsage] = useState(initialUsage);
    const [section, setSection] = useState<Section>('tabs');
    const [busy, setBusy] = useState(false);
    const dirty = useMemo(() => JSON.stringify(draft) !== JSON.stringify(config(saved)), [draft, saved]);
    const nf = useMemo(() => new Intl.NumberFormat(lang, { notation: 'compact', maximumFractionDigits: 1 }), [lang]);
    const tabName = (key: string) => t('tab_' + key);

    function fail(error: unknown) {
        const fields = error instanceof MediaApiError ? error.fields : {};
        toast.error(fields.revision ? t('conflict') : Object.values(fields)[0]?.[0] ?? t('error'));
    }
    async function save() {
        setBusy(true);
        try { const res = await mediaApi<{ settings: Settings }>(endpoints.save, 'PUT', { revision: saved.revision, ...draft, action: section === 'usage' ? 'saved' : section }); setSaved(res.settings); setDraft(config(res.settings)); toast.success(t('saved')); } catch (error) { fail(error); } finally { setBusy(false); }
    }
    const setTab = (key: string, change: Partial<Tab>) => setDraft((d) => ({ ...d, tabs: { ...d.tabs, [key]: { ...d.tabs[key], ...change } } }));
    const move = <T,>(list: T[], index: number, by: number) => { const next = [...list]; const target = index + by; if (target < 0 || target >= next.length) return list; [next[index], next[target]] = [next[target], next[index]]; return next; };

    return <AppLayout frame="preferences" area="admin" adminPage="mediaLibrary" breadcrumbLabel={t('title')}><Head title={t('title')} /><section className="mla">
        <header className="mla-head">
            <div className="mla-title"><span><StudioIcon name="library" /></span><div><h1>{t('title')}</h1><p>{t('subtitle')}</p></div></div>
            <div className="mla-head-actions">{dirty && <em>{t('unsaved')}</em>}
                <button type="button" className="media-button mla-btn" disabled={!dirty || busy} onClick={() => setDraft(config(saved))}>{t('discard')}</button>
                <button type="button" className="media-button primary mla-btn" disabled={!dirty || busy} onClick={() => void save()}>{busy ? <StudioIcon name="loader" className="mla-spin" /> : <StudioIcon name="save" />}{t('save')}</button></div>
        </header>

        <KeyCard saved={saved} usage={usage} endpoints={endpoints} t={t} lang={lang} onSettings={(s) => { setSaved((prev) => ({ ...prev, revision: s.revision, key_set: s.key_set, key_hint: s.key_hint })); }} onUsage={setUsage} fail={fail} />

        <nav className="mla-sections">{SECTIONS.map((s) => <button type="button" key={s.key} className={section === s.key ? 'is-on' : ''} onClick={() => setSection(s.key)}><StudioIcon name={s.icon} />{t('s_' + s.key)}
            {s.key === 'channels' && draft.channels.length > 0 && <b>{draft.channels.length}</b>}{s.key === 'picks' && draft.picks.length > 0 && <b>{draft.picks.length}</b>}{s.key === 'hidden' && draft.hidden.length > 0 && <b>{draft.hidden.length}</b>}</button>)}</nav>

        {section === 'tabs' && <Panel hint={t('tabsHint')}>
            <ul className="mla-tabs">{draft.order.map((key, index) => { const tab = draft.tabs[key]; return <li key={key} className={tab.enabled ? '' : 'is-off'}>
                <div className="mla-tab-row">
                    <span className="mla-order"><button type="button" aria-label={t('up')} disabled={index === 0} onClick={() => setDraft((d) => ({ ...d, order: move(d.order, index, -1) }))}><StudioIcon name="move-up" /></button>
                        <button type="button" aria-label={t('down')} disabled={index === draft.order.length - 1} onClick={() => setDraft((d) => ({ ...d, order: move(d.order, index, 1) }))}><StudioIcon name="move-down" /></button></span>
                    <strong>{tabName(key)}</strong>
                    <Field label={t('length')} value={tab.length} onChange={(length) => setTab(key, { length })} options={options.lengths.map((l) => ({ value: l, label: t('l_' + l) }))} />
                    <Field label={t('country')} value={tab.country} onChange={(country) => setTab(key, { country })} options={options.countries.map((c) => ({ value: c, label: ct('c_' + c) }))} />
                    <Switch on={tab.enabled} onClick={() => setTab(key, { enabled: !tab.enabled })} label={tab.enabled ? t('on') : t('off')} />
                </div>
                <Keywords list={tab.keywords} onChange={(keywords) => setTab(key, { keywords })} t={t} />
            </li>; })}</ul>
        </Panel>}

        {section === 'channels' && <Panel hint={t('channelsHint')}>
            <Lookup type="channel" placeholder={t('channelPlaceholder')} endpoint={endpoints.lookup} t={t} render={(found: Channel, reset) => {
                const exists = draft.channels.some((c) => c.id === found.id);
                return <ChannelAdd found={found} exists={exists} tabs={options.tabs} tabName={tabName} t={t} nf={nf} onAdd={(tabs) => { setDraft((d) => ({ ...d, channels: [...d.channels, { ...found, tabs, enabled: true }] })); reset(); }} />;
            }} />
            {draft.channels.length === 0 ? <Empty text={t('noChannels')} /> : <ul className="mla-list">{draft.channels.map((c, i) => <li key={c.id} className={c.enabled ? '' : 'is-off'}>
                <span className="mla-avatar">{c.thumbnail ? <img src={c.thumbnail} alt="" /> : <StudioIcon name="youtube" />}</span>
                <div className="mla-list-text"><strong>{c.title}</strong><small>{t('subs', { n: nf.format(c.subscribers || 0) })}</small></div>
                <div className="mla-chips">{options.tabs.map((tab) => <button type="button" key={tab} className={c.tabs.includes(tab) ? 'is-on' : ''} onClick={() => setDraft((d) => ({ ...d, channels: d.channels.map((x, j) => (j === i ? { ...x, tabs: x.tabs.includes(tab) ? x.tabs.filter((y) => y !== tab) : [...x.tabs, tab] } : x)) }))}>{tabName(tab)}</button>)}</div>
                <Switch on={c.enabled} onClick={() => setDraft((d) => ({ ...d, channels: d.channels.map((x, j) => (j === i ? { ...x, enabled: !x.enabled } : x)) }))} label={c.enabled ? t('on') : t('off')} />
                <button type="button" className="mla-icon is-danger" aria-label={t('remove')} onClick={() => setDraft((d) => ({ ...d, channels: d.channels.filter((_, j) => j !== i) }))}><StudioIcon name="trash" /></button>
            </li>)}</ul>}
        </Panel>}

        {section === 'picks' && <Panel hint={t('picksHint')}>
            <Lookup type="video" placeholder={t('videoPlaceholder')} endpoint={endpoints.lookup} t={t} render={(found: Video, reset) => <PickAdd found={found} exists={draft.picks.some((p) => p.id === found.id)} tabs={['trending', ...draft.order, 'free']} tabName={tabName} t={t}
                onAdd={(tab, label) => { setDraft((d) => ({ ...d, picks: [...d.picks, { ...found, tab, label: label || null }] })); reset(); }} />} />
            {draft.picks.length === 0 ? <Empty text={t('noPicks')} /> : <ul className="mla-list">{draft.picks.map((p, i) => <li key={p.source + p.id + p.tab}>
                <span className="mla-order"><button type="button" aria-label={t('up')} disabled={i === 0} onClick={() => setDraft((d) => ({ ...d, picks: move(d.picks, i, -1) }))}><StudioIcon name="move-up" /></button>
                    <button type="button" aria-label={t('down')} disabled={i === draft.picks.length - 1} onClick={() => setDraft((d) => ({ ...d, picks: move(d.picks, i, 1) }))}><StudioIcon name="move-down" /></button></span>
                <span className="mla-thumb">{p.thumbnail && <img src={p.thumbnail} alt="" />}</span>
                <div className="mla-list-text"><strong>{p.title}</strong><small>{p.channel}{p.duration ? ' · ' + clock(p.duration) : ''}</small></div>
                <Field label={t('tab')} value={p.tab} onChange={(tab) => setDraft((d) => ({ ...d, picks: d.picks.map((x, j) => (j === i ? { ...x, tab } : x)) }))} options={['trending', ...draft.order, 'free'].map((tab) => ({ value: tab, label: tabName(tab) }))} />
                <input className="mla-input is-small" value={p.label ?? ''} maxLength={24} placeholder={t('labelPlaceholder')} aria-label={t('label')} onChange={(e) => setDraft((d) => ({ ...d, picks: d.picks.map((x, j) => (j === i ? { ...x, label: e.target.value } : x)) }))} />
                <button type="button" className="mla-icon is-danger" aria-label={t('remove')} onClick={() => setDraft((d) => ({ ...d, picks: d.picks.filter((_, j) => j !== i) }))}><StudioIcon name="trash" /></button>
            </li>)}</ul>}
        </Panel>}

        {section === 'hidden' && <Panel hint={t('hiddenHint')}>
            <div className="mla-hide-grid">
                <div><h3><StudioIcon name="folder-play" />{t('hideVideo')}</h3><Lookup type="video" placeholder={t('videoPlaceholder')} endpoint={endpoints.lookup} t={t} render={(found: Video, reset) => <HideAdd title={found.title} sub={found.channel} thumb={found.thumbnail} exists={draft.hidden.some((h) => h.type === 'video' && h.id === found.id)} t={t}
                    onAdd={(reason) => { setDraft((d) => ({ ...d, hidden: [{ type: 'video', id: found.id, title: found.title, reason: reason || null, at: new Date().toISOString() }, ...d.hidden] })); reset(); }} />} /></div>
                <div><h3><StudioIcon name="youtube" />{t('hideChannel')}</h3><Lookup type="channel" placeholder={t('channelPlaceholder')} endpoint={endpoints.lookup} t={t} render={(found: Channel, reset) => <HideAdd title={found.title} sub={t('subs', { n: nf.format(found.subscribers || 0) })} thumb={found.thumbnail} exists={draft.hidden.some((h) => h.type === 'channel' && h.id === found.id)} t={t}
                    onAdd={(reason) => { setDraft((d) => ({ ...d, hidden: [{ type: 'channel', id: found.id, title: found.title, reason: reason || null, at: new Date().toISOString() }, ...d.hidden] })); reset(); }} />} /></div>
            </div>
            {draft.hidden.length === 0 ? <Empty text={t('noHidden')} /> : <ul className="mla-list">{draft.hidden.map((h, i) => <li key={h.type + h.id}>
                <span className={'mla-type is-' + h.type}>{h.type === 'video' ? t('video') : t('channel')}</span>
                <div className="mla-list-text"><strong>{h.title}</strong><small>{[h.reason, h.at ? new Date(h.at).toLocaleDateString(lang) : ''].filter(Boolean).join(' · ')}</small></div>
                <button type="button" className="media-button mla-btn" onClick={() => setDraft((d) => ({ ...d, hidden: d.hidden.filter((_, j) => j !== i) }))}><StudioIcon name="eye" />{t('unhide')}</button>
            </li>)}</ul>}
        </Panel>}

        {section === 'downloads' && <Panel hint={t('downloadsHint')}>
            <Downloads saved={saved} status={initialImports} endpoints={endpoints} t={t} lang={lang} fail={fail} onSaved={(s) => setSaved((prev) => ({ ...prev, revision: s.revision, imports: s.imports }))} />
        </Panel>}
        {section === 'usage' && <Panel hint={t('quotaHint')}>
            <div className="mla-usage">
                <div className="mla-card"><h3><StudioIcon name="search" />{t('topSearches')}</h3>{Object.keys(usage.searches).length === 0 ? <Empty text={t('nothingYet')} /> : <ol className="mla-rank">{Object.entries(usage.searches).map(([q, n]) => <li key={q}><span>{q}</span><b>{t('times', { n })}</b></li>)}</ol>}</div>
                <div className="mla-card"><h3><StudioIcon name="send-to" />{t('topSent')}</h3>{usage.sent.length === 0 ? <Empty text={t('nothingYet')} /> : <ol className="mla-rank">{usage.sent.map((s) => <li key={s.key}><span>{s.title}</span><b>{t('times', { n: s.count })}</b></li>)}</ol>}</div>
            </div>
        </Panel>}
    </section></AppLayout>;
}

type T = (key: string, vars?: Record<string, string | number>) => string;

/** The app's dropdown with a small caption in front (same as other admin forms). */
function Field({ label, value, options, onChange }: { label: string; value: string; options: { value: string; label: string }[]; onChange: (v: string) => void }) {
    return <div className="mla-field"><span>{label}</span><SelectField label={label} value={value} onChange={onChange} options={options} /></div>;
}
/** Link-import protection: hourly cap, spacing, auto-pause and the kept-video cache (YouTubeGuard). */
function Downloads({ saved, status: initialStatus, endpoints, t, lang, fail, onSaved }: { saved: Settings; status: ImportStatus; endpoints: Props['endpoints']; t: T; lang: string; fail: (e: unknown) => void; onSaved: (s: Settings) => void }) {
    const toast = useToast();
    const [form, setForm] = useState<Imports>(saved.imports);
    const [status, setStatus] = useState(initialStatus);
    const [busy, setBusy] = useState(false);
    const dirty = JSON.stringify(form) !== JSON.stringify(saved.imports);
    const fields: { key: keyof Imports; max: number; unit: string }[] = [
        { key: 'hourly_max', max: 10000, unit: t('perHour') }, { key: 'gap_seconds', max: 600, unit: t('seconds') },
        { key: 'pause_after', max: 50, unit: t('inARow') }, { key: 'pause_minutes', max: 1440, unit: t('minutes') },
        { key: 'cache_days', max: 90, unit: t('days') }, { key: 'cache_gb', max: 2000, unit: 'GB' },
    ];
    async function save() {
        setBusy(true);
        try { const res = await mediaApi<{ settings: Settings; imports: ImportStatus }>(endpoints.imports, 'PUT', { revision: saved.revision, ...form }); onSaved(res.settings); setForm(res.settings.imports); setStatus(res.imports); toast.success(t('saved')); } catch (error) { fail(error); } finally { setBusy(false); }
    }
    async function resume() {
        setBusy(true);
        try { const res = await mediaApi<{ imports: ImportStatus }>(endpoints.resume, 'POST', {}); setStatus(res.imports); toast.success(t('resumed')); } catch (error) { fail(error); } finally { setBusy(false); }
    }
    const gb = (bytes: number) => new Intl.NumberFormat(lang, { maximumFractionDigits: 1 }).format(bytes / 1073741824) + ' GB';
    return <div className="mla-downloads">
        <div className="mla-dl-status">
            {status.paused_until ? <p className="is-paused"><StudioIcon name="alert" /><span><b>{t('dlPaused')}</b>{t('dlPausedUntil', { time: new Date(status.paused_until).toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' }) })}</span><button type="button" className="media-button mla-btn" disabled={busy} onClick={() => void resume()}><StudioIcon name="play" />{t('resumeNow')}</button></p>
                : <p className="is-ok"><StudioIcon name="check" /><span><b>{t('dlRunning')}</b>{t('dlThisHour', { n: status.downloads_this_hour })}</span></p>}
            <p><StudioIcon name="archive" /><span><b>{t('dlCache', { n: status.cache_files })}</b>{gb(status.cache_bytes)} · {t('dlSaved', { n: status.cache_hits })}</span></p>
        </div>
        <div className="mla-dl-grid">{fields.map(({ key, max, unit }) => <label key={key} className="mla-dl-field"><span>{t('dl_' + key)}</span>
            <div><input type="number" min={0} max={max} value={form[key]} onChange={(e) => setForm((f) => ({ ...f, [key]: Math.max(0, Math.min(max, Math.round(Number(e.target.value) || 0))) }))} /><em>{unit}</em></div>
            <small>{t('dl_' + key + '_hint')}</small></label>)}</div>
        <div className="mla-dl-actions"><button type="button" className="media-button primary mla-btn" disabled={!dirty || busy} onClick={() => void save()}>{busy ? <StudioIcon name="loader" className="mla-spin" /> : <StudioIcon name="save" />}{t('save')}</button></div>
    </div>;
}
function Panel({ hint, children }: { hint: string; children: ReactNode }) { return <div className="mla-panel"><p className="mla-hint"><StudioIcon name="info" />{hint}</p>{children}</div>; }
function Empty({ text }: { text: string }) { return <p className="mla-empty">{text}</p>; }
function Switch({ on, onClick, label }: { on: boolean; onClick: () => void; label: string }) { return <button type="button" role="switch" aria-checked={on} className={'mla-switch' + (on ? ' is-on' : '')} onClick={onClick}><i /><span>{label}</span></button>; }

function Keywords({ list, onChange, t }: { list: string[]; onChange: (list: string[]) => void; t: T }) {
    const [text, setText] = useState('');
    const add = () => { const v = text.trim().slice(0, 40); if (v && !list.includes(v) && list.length < 10) onChange([...list, v]); setText(''); };
    return <div className="mla-keywords"><span className="mla-kw-label">{t('keywords')}</span>
        {list.map((k) => <span className="mla-kw" key={k}>{k}<button type="button" aria-label={t('remove')} onClick={() => onChange(list.filter((x) => x !== k))}><StudioIcon name="close" /></button></span>)}
        {list.length < 10 && <input value={text} placeholder={'+ ' + t('addKeyword')} maxLength={40} onChange={(e) => setText(e.target.value)} onBlur={add} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); add(); } }} />}
    </div>;
}

function Lookup<R>({ type, placeholder, endpoint, t, render }: { type: 'channel' | 'video'; placeholder: string; endpoint: string; t: T; render: (found: R, reset: () => void) => ReactNode }) {
    const [url, setUrl] = useState('');
    const [busy, setBusy] = useState(false);
    const [found, setFound] = useState<R | null>(null);
    const [error, setError] = useState('');
    async function find() {
        if (!url.trim()) return;
        setBusy(true); setError(''); setFound(null);
        try { const res = await mediaApi<Record<string, R>>(endpoint, 'POST', { type, url: url.trim() }); setFound(res[type]); }
        catch (e) { setError(e instanceof MediaApiError && Object.values(e.fields)[0]?.[0] ? Object.values(e.fields)[0][0] : t('error')); }
        finally { setBusy(false); }
    }
    return <div className="mla-lookup">
        <form onSubmit={(e) => { e.preventDefault(); void find(); }}><input className="mla-input" value={url} onChange={(e) => setUrl(e.target.value)} placeholder={placeholder} maxLength={300} />
            <button type="submit" className="media-button mla-btn" disabled={busy || !url.trim()}>{busy ? <StudioIcon name="loader" className="mla-spin" /> : <StudioIcon name="search" />}{t('find')}</button></form>
        {error && <p className="mla-error"><StudioIcon name="alert" />{error}</p>}
        {found && render(found, () => { setFound(null); setUrl(''); })}
    </div>;
}

function ChannelAdd({ found, exists, tabs, tabName, t, nf, onAdd }: { found: Channel; exists: boolean; tabs: string[]; tabName: (k: string) => string; t: T; nf: Intl.NumberFormat; onAdd: (tabs: string[]) => void }) {
    const [picked, setPicked] = useState<string[]>(['dhamma', 'recaps'].filter((x) => tabs.includes(x)).slice(0, 1));
    return <div className="mla-found"><span className="mla-avatar">{found.thumbnail ? <img src={found.thumbnail} alt="" /> : <StudioIcon name="youtube" />}</span>
        <div className="mla-list-text"><strong>{found.title}</strong><small>{t('subs', { n: nf.format(found.subscribers || 0) })}</small></div>
        <div className="mla-chips"><span>{t('showIn')}</span>{tabs.map((tab) => <button type="button" key={tab} className={picked.includes(tab) ? 'is-on' : ''} onClick={() => setPicked((p) => (p.includes(tab) ? p.filter((x) => x !== tab) : [...p, tab]))}>{tabName(tab)}</button>)}</div>
        <button type="button" className="media-button primary mla-btn" disabled={exists || picked.length === 0} onClick={() => onAdd(picked)}><StudioIcon name="plus" />{exists ? t('already') : t('add')}</button></div>;
}

function PickAdd({ found, exists, tabs, tabName, t, onAdd }: { found: Video; exists: boolean; tabs: string[]; tabName: (k: string) => string; t: T; onAdd: (tab: string, label: string) => void }) {
    const [tab, setTab] = useState(found.source === 'archive' ? 'free' : tabs[1] ?? 'trending');
    const [label, setLabel] = useState('');
    return <div className="mla-found"><span className="mla-thumb">{found.thumbnail && <img src={found.thumbnail} alt="" />}</span>
        <div className="mla-list-text"><strong>{found.title}</strong><small>{found.channel}{found.duration ? ' · ' + clock(found.duration) : ''}</small></div>
        <Field label={t('tab')} value={tab} onChange={setTab} options={tabs.map((k) => ({ value: k, label: tabName(k) }))} />
        <input className="mla-input is-small" value={label} maxLength={24} placeholder={t('labelPlaceholder')} aria-label={t('label')} onChange={(e) => setLabel(e.target.value)} />
        <button type="button" className="media-button primary mla-btn" disabled={exists} onClick={() => onAdd(tab, label.trim())}><StudioIcon name="plus" />{exists ? t('already') : t('add')}</button></div>;
}

function HideAdd({ title, sub, thumb, exists, t, onAdd }: { title: string; sub: string; thumb: string | null; exists: boolean; t: T; onAdd: (reason: string) => void }) {
    const [reason, setReason] = useState('');
    return <div className="mla-found is-stack"><div className="mla-found-row"><span className="mla-thumb">{thumb && <img src={thumb} alt="" />}</span><div className="mla-list-text"><strong>{title}</strong><small>{sub}</small></div></div>
        <div className="mla-found-row"><input className="mla-input" value={reason} maxLength={200} placeholder={t('reason')} onChange={(e) => setReason(e.target.value)} />
            <button type="button" className="media-button mla-btn is-danger" disabled={exists} onClick={() => onAdd(reason.trim())}><StudioIcon name="eye-off" />{exists ? t('already') : t('hide')}</button></div></div>;
}

function KeyCard({ saved, usage, endpoints, t, lang, onSettings, onUsage, fail }: { saved: Settings; usage: Usage; endpoints: Props['endpoints']; t: T; lang: string; onSettings: (s: Settings) => void; onUsage: (u: Usage) => void; fail: (e: unknown) => void }) {
    const toast = useToast();
    const [key, setKey] = useState('');
    const [busy, setBusy] = useState<'' | 'save' | 'clear' | 'test'>('');
    const [confirm, setConfirm] = useState(false);
    const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);
    const pct = Math.min(100, Math.round((usage.quota.used / usage.quota.limit) * 100));
    async function store(clear: boolean) {
        setBusy(clear ? 'clear' : 'save'); setResult(null);
        try { const res = await mediaApi<{ settings: Settings }>(endpoints.key, 'PUT', clear ? { revision: saved.revision, clear: true } : { revision: saved.revision, key: key.trim() }); onSettings(res.settings); setKey(''); setConfirm(false); toast.success(clear ? t('keyRemoved') : t('keySaved')); }
        catch (error) { fail(error); } finally { setBusy(''); }
    }
    async function test() {
        setBusy('test'); setResult(null);
        try { const res = await mediaApi<{ ok: boolean; reason: string | null; usage: Usage }>(endpoints.test, 'POST', {}); onUsage(res.usage); setResult({ ok: res.ok, text: res.ok ? t('testOk') : res.reason === 'limit' ? t('testLimit') : res.reason === 'network' ? t('testNetwork') : t('testKey') }); }
        catch { setResult({ ok: false, text: t('testNetwork') }); } finally { setBusy(''); }
    }
    return <div className="mla-key">
        <div className="mla-key-main">
            <div className="mla-key-head"><span className="mla-key-icon"><StudioIcon name="key" /></span><strong>{t('apiTitle')}</strong><span className={'mla-pill' + (saved.key_set ? ' is-ok' : '')}><i />{saved.key_set ? t('connected') : t('notSet')}</span>{saved.key_hint && <code>{saved.key_hint}</code>}</div>
            <p className="mla-hint is-plain">{t('apiHint')}</p>
            <form className="mla-key-form" onSubmit={(e) => { e.preventDefault(); if (key.trim()) void store(false); }}>
                <input className="mla-input" type="password" autoComplete="off" spellCheck={false} value={key} onChange={(e) => setKey(e.target.value)} placeholder={t('keyPlaceholder')} pattern="[A-Za-z0-9_\-]{20,80}" />
                <button type="submit" className="media-button primary mla-btn" disabled={!key.trim() || !!busy}>{busy === 'save' ? <StudioIcon name="loader" className="mla-spin" /> : <StudioIcon name="save" />}{t('saveKey')}</button>
                <button type="button" className="media-button mla-btn" disabled={!saved.key_set || !!busy} onClick={() => void test()}>{busy === 'test' ? <StudioIcon name="loader" className="mla-spin" /> : <StudioIcon name="activity" />}{t('test')}</button>
                {saved.key_set && <button type="button" className="media-button mla-btn is-danger" disabled={!!busy} onClick={() => setConfirm(true)}><StudioIcon name="trash" />{t('clearKey')}</button>}
            </form>
            {result && <p className={'mla-result' + (result.ok ? ' is-ok' : '')}><StudioIcon name={result.ok ? 'check' : 'alert'} />{result.text}</p>}
        </div>
        <div className="mla-key-side">
            <div className="mla-meter"><div><span>{t('quota')}</span><b>{usage.quota.exhausted ? t('exhausted') : t('units', { used: usage.quota.used.toLocaleString(lang), limit: usage.quota.limit.toLocaleString(lang) })}</b></div>
                <span className={'mla-bar' + (pct >= 90 || usage.quota.exhausted ? ' is-over' : pct >= 70 ? ' is-warn' : '')}><i style={{ width: (usage.quota.exhausted ? 100 : pct) + '%' }} /></span></div>
            <div className="mla-meter"><div><span>{t('hitRate')}</span><b>{usage.hit_rate === null ? '—' : usage.hit_rate + '%'}</b></div><span className="mla-bar is-mint"><i style={{ width: (usage.hit_rate ?? 0) + '%' }} /></span></div>
        </div>
        <ConfirmDialog open={confirm} message={t('confirmClear')} onConfirm={() => void store(true)} onClose={() => setConfirm(false)} busy={busy === 'clear'} />
    </div>;
}
