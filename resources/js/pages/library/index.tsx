import { Head, Link, router } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode, type RefObject } from 'react';
import AppLayout from '@/layouts/app-layout';
import { StudioIcon, type IconName } from '@/components/studio-icon';
import { ActionTooltip } from '@/components/action-tooltip';
import { MediaDialog, SelectField } from '@/components/media-workflow';
import { mediaApi, MediaApiError } from '@/lib/media-api';
import { useLibraryMediaText } from '@/lib/media-library-i18n';
import { useToast } from '@/lib/toast';
import emptyArt from '../../../images/library-empty.svg';
import '../../../css/media-library.css';

type Source = 'youtube' | 'archive';
type Status = 'todo' | 'progress' | 'done';
type Workflow = 'movie' | 'translate' | 'subtitles' | 'shorts';
type Item = {
    source: Source; id: string; title: string; channel: string; channel_id: string; thumbnail: string | null; duration: number; views: number; likes: number;
    published_at: string | null; license: 'cc' | 'standard' | 'public_domain'; live: string | null; url: string; description?: string; label?: string | null;
    saved: { id: number; status: Status; note?: string } | null; project: number | null;
};
type Counts = { all: number; todo: number; progress: number; done: number };
type Feed = { items: Item[]; hot: Item[]; picks: Item[]; next: string | null; stale: boolean; limited: boolean; not_ready?: boolean; error: string | null; counts?: Counts };
type Rule = { access: string; max: number | null; available: number | null };
type Plan = { active: boolean; testing: boolean; workflows: Record<Workflow, Rule> };
type Blocker = 'no_plan' | 'not_included' | 'too_long' | 'no_minutes' | null;
type Endpoints = { feed: string; video: string; saved: string; send: string; billing: string; plan: string; project: string };
type Props = { plan: Plan; tabs: string[]; tabDefaults: Record<string, { length: string; country: string }>; pickTabs: string[]; youtubeReady: boolean; limited: boolean; savedCounts: Counts; endpoints: Endpoints };
type Filters = { q: string; source: string; country: string; length: string; uploaded: string; sort: string; genre: string; decade: string; free: boolean; fits: boolean; status: string };

const WORKFLOWS: Workflow[] = ['movie', 'translate', 'subtitles', 'shorts'];
const WF_ICON: Record<Workflow, IconName> = { movie: 'folder-play', translate: 'translate', subtitles: 'captions', shorts: 'scissors' };
const TAB_ICON: Record<string, IconName> = { trending: 'flame', movies: 'folder-play', series: 'layers', anime: 'sparkles', football: 'activity', dhamma: 'landmark', recaps: 'star', free: 'archive', saved: 'bookmark' };
const COUNTRIES = ['world', 'MM', 'TH', 'US', 'GB', 'IN', 'JP', 'KR', 'HK', 'TW', 'PH', 'ID', 'VN'];
const LENGTHS = ['any', 'short', 'medium', 'long', 'full'];
const GENRES = ['Action', 'Horror', 'Comedy', 'Romance', 'Thriller', 'Sci-Fi', 'Animation', 'Family', 'Thai', 'Korean', 'Chinese', 'Indian', 'Myanmar'];
const FREE_GENRES = ['Drama', 'Comedy', 'Horror', 'Western', 'Film Noir', 'Science Fiction', 'Silent', 'Animation', 'Crime', 'Adventure'];
const DECADES = ['1910', '1920', '1930', '1940', '1950', '1960', '1970'];
const RECENT_KEY = 'ai-media.library.recent';

const blank = (tab: string, defaults: Props['tabDefaults']): Filters => ({
    q: '', source: 'all', country: defaults[tab]?.country ?? 'world', length: defaults[tab]?.length ?? 'any', uploaded: 'any',
    sort: tab === 'free' ? 'views' : tab === 'saved' ? 'newest' : 'relevance', genre: '', decade: '', free: false, fits: false, status: 'all',
});

function blockerFor(plan: Plan, workflow: Workflow, duration: number): Blocker {
    const rule = plan.workflows[workflow];
    if (!plan.active) return 'no_plan';
    if (!rule || rule.access !== 'included') return 'not_included';
    if (rule.max !== null && duration > rule.max) return 'too_long';
    if (rule.available !== null && duration > rule.available) return 'no_minutes';
    return null;
}
const fitsAny = (plan: Plan, duration: number) => WORKFLOWS.some((wf) => blockerFor(plan, wf, duration) === null);
const minutes = (seconds: number) => Math.max(0, Math.ceil(seconds / 60));
const clock = (seconds: number) => { const s = Math.max(0, Math.round(seconds)); const h = Math.floor(s / 3600), m = Math.floor(s / 60) % 60, r = s % 60; return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(r).padStart(2, '0'); };
function readRecent(): string[] { try { const v = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]'); return Array.isArray(v) ? v.filter((x) => typeof x === 'string').slice(0, 6) : []; } catch { return []; } }
function writeRecent(list: string[]) { try { localStorage.setItem(RECENT_KEY, JSON.stringify(list.slice(0, 6))); } catch { /* private mode */ } }
/** A pasted YouTube or archive.org link opens that video directly. */
function linkTarget(text: string): { source: Source; id: string } | null {
    const yt = text.match(/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|shorts\/|live\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/);
    if (yt) return { source: 'youtube', id: yt[1] };
    const ar = text.match(/archive\.org\/(?:details|embed)\/([A-Za-z0-9._-]{1,100})/);
    return ar ? { source: 'archive', id: ar[1] } : null;
}

export default function MediaLibraryPage(props: Props) {
    const { plan, tabs, tabDefaults, youtubeReady, endpoints } = props;
    const { t, lang } = useLibraryMediaText();
    const toast = useToast();
    const initialTab = (() => { if (typeof window === 'undefined') return tabs[0]; const v = new URLSearchParams(window.location.search).get('tab') || ''; return tabs.includes(v) ? v : !youtubeReady && tabs.includes('free') ? 'free' : tabs[0]; })();
    const [tab, setTab] = useState(initialTab);
    // Saved opens from the header, so the tab row only lists what to browse.
    const navTabs = tabs.filter((key) => key !== 'saved' && key !== 'trending');
    const home = youtubeReady ? navTabs[0] ?? 'free' : 'free';
    const [filters, setFilters] = useState<Filters>(() => blank(initialTab, tabDefaults));
    const [draft, setDraft] = useState('');
    const [feed, setFeed] = useState<Feed | null>(null);
    const [items, setItems] = useState<Item[]>([]);
    const [loading, setLoading] = useState(true);
    const [more, setMore] = useState(false);
    const [failed, setFailed] = useState(false);
    const [counts, setCounts] = useState<Counts>(props.savedCounts);
    const [drawer, setDrawer] = useState<{ source: Source; id: string; seed?: Item } | null>(null);
    const [sending, setSending] = useState<Item | null>(null);
    const [sheet, setSheet] = useState(false);
    const [recentOpen, setRecentOpen] = useState(false);
    const [recent, setRecent] = useState<string[]>([]);
    const [selected, setSelected] = useState<number[]>([]);
    const searchRef = useRef<HTMLInputElement>(null);
    const sentinel = useRef<HTMLDivElement>(null);
    const hotRail = useRef<HTMLDivElement>(null);
    const pickRail = useRef<HTMLDivElement>(null);
    const request = useRef<AbortController | null>(null);
    const nf = useMemo(() => new Intl.NumberFormat(lang, { notation: 'compact', maximumFractionDigits: 1 }), [lang]);
    // Feed loading reads text and toasts through a ref so it never re-runs just because they changed identity.
    const notify = useRef({ t, toast });
    notify.current = { t, toast };

    useEffect(() => { setRecent(readRecent()); }, []);
    // "/" focuses the search box from anywhere on the page.
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            const target = event.target as HTMLElement;
            if (event.key === '/' && !event.ctrlKey && !event.metaKey && !['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) && !target.isContentEditable) { event.preventDefault(); searchRef.current?.focus(); }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const params = useCallback((page: string) => {
        const p: Record<string, string> = { tab, page };
        if (tab === 'saved') { p.status = filters.status; p.sort = filters.sort; return p; }
        Object.assign(p, { q: filters.q, source: tab === 'free' ? 'archive' : filters.source, sort: filters.sort });
        if (tab === 'free') { if (filters.genre) p.genre = filters.genre; if (filters.decade) p.decade = filters.decade; return p; }
        Object.assign(p, { country: filters.country, length: filters.length, uploaded: filters.uploaded, free: filters.free ? '1' : '0' });
        if (filters.genre) p.genre = filters.genre;
        return p;
    }, [tab, filters]);

    const load = useCallback(async (page = '') => {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        if (page) setMore(true); else { setLoading(true); setFailed(false); }
        try {
            const data = await mediaApi<Feed>(endpoints.feed + '?' + new URLSearchParams(params(page)), 'GET', undefined, controller.signal);
            if (controller.signal.aborted) return;
            setFeed((prev) => (page && prev ? { ...data, hot: prev.hot, picks: prev.picks } : data));
            setItems((prev) => { if (!page) return data.items; const seen = new Set(prev.map((i) => i.source + i.id)); return [...prev, ...data.items.filter((i) => !seen.has(i.source + i.id))]; });
            if (data.counts) setCounts(data.counts);
        } catch (error) {
            if (controller.signal.aborted) return;
            if (!page) setFailed(true); else notify.current.toast.error(notify.current.t('networkError'));
            void error;
        } finally {
            if (!controller.signal.aborted) { setLoading(false); setMore(false); }
        }
    }, [endpoints.feed, params]);

    // One request per distinct filter set (a re-render or a double effect never re-fetches the same page).
    const loadedKey = useRef('');
    useEffect(() => {
        const key = JSON.stringify(params(''));
        if (key === loadedKey.current) return;
        loadedKey.current = key;
        setSelected([]);
        void load();
    }, [load, params]);
    useEffect(() => { const url = new URL(window.location.href); url.searchParams.set('tab', tab); window.history.replaceState(window.history.state, '', url); }, [tab]);

    // Infinite scroll: the next page loads when the sentinel nears the viewport; "Load more" stays as a fallback.
    useEffect(() => {
        const node = sentinel.current;
        if (!node || !feed?.next || loading) return;
        const observer = new IntersectionObserver((entries) => { if (entries[0].isIntersecting && !more) void load(feed.next!); }, { rootMargin: '600px 0px' });
        observer.observe(node);
        return () => observer.disconnect();
    }, [feed?.next, loading, more, load]);

    function switchTab(next: string) {
        if (next === tab) return;
        setTab(next); setDraft(''); setSheet(false); setItems([]); setFeed(null);
        setFilters(blank(next, tabDefaults));
    }
    function patch(change: Partial<Filters>) { setFilters((prev) => ({ ...prev, ...change })); }
    function submitSearch(text = draft) {
        const q = text.trim();
        setRecentOpen(false);
        const target = linkTarget(q);
        if (target) { setDrawer(target); setDraft(''); return; }
        if (q) { const list = [q, ...recent.filter((r) => r.toLowerCase() !== q.toLowerCase())].slice(0, 6); setRecent(list); writeRecent(list); }
        if (tab === 'saved' && q) { setTab(home); setFilters({ ...blank(home, tabDefaults), q }); return; }
        patch({ q });
    }
    function clearFilters() { setFilters({ ...blank(tab, tabDefaults), q: filters.q }); }

    // Keeps a saved/unsaved change in every list on the page.
    function mark(item: Item, saved: Item['saved']) {
        const same = (i: Item) => i.source === item.source && i.id === item.id;
        setItems((list) => (tab === 'saved' && !saved ? list.filter((i) => !same(i)) : list.map((i) => (same(i) ? { ...i, saved } : i))));
        setFeed((f) => (f ? { ...f, hot: f.hot.map((i) => (same(i) ? { ...i, saved } : i)), picks: f.picks.map((i) => (same(i) ? { ...i, saved } : i)) } : f));
    }
    async function toggleSave(item: Item) {
        try {
            if (item.saved) {
                const res = await mediaApi<{ counts: Counts }>(endpoints.saved, 'DELETE', { ids: [item.saved.id] });
                setCounts(res.counts); mark(item, null); toast.success(t('removedToast'));
                return null;
            }
            const res = await mediaApi<{ item: Item; counts: Counts }>(endpoints.saved, 'POST', { source: item.source, id: item.id, title: item.title, channel: item.channel, thumbnail: item.thumbnail, duration: item.duration, license: item.license });
            setCounts(res.counts); mark(item, res.item.saved); toast.success(t('savedToast'));
            return res.item.saved;
        } catch { toast.error(t('error')); return item.saved; }
    }
    async function bulk(status: Status | 'remove') {
        if (!selected.length) return;
        try {
            const res = status === 'remove' ? await mediaApi<{ counts: Counts }>(endpoints.saved, 'DELETE', { ids: selected }) : await mediaApi<{ counts: Counts }>(endpoints.saved, 'PATCH', { ids: selected, status });
            setCounts(res.counts); setSelected([]); void load();
        } catch { toast.error(t('error')); }
    }

    const openStatus = (status: Status) => { if (tab !== 'saved') { setTab('saved'); setDraft(''); setSheet(false); setItems([]); setFeed(null); setFilters({ ...blank('saved', tabDefaults), status }); } else patch({ status }); };
    const youtubeTab = tab !== 'free' && tab !== 'saved';
    const notReady = youtubeTab && (!youtubeReady || feed?.not_ready) && filters.source !== 'archive';
    const shown = filters.fits ? items.filter((i) => fitsAny(plan, i.duration)) : items;
    const hot = !filters.q && feed?.hot?.length ? feed.hot : [];
    const picks = feed?.picks ?? [];
    const filterCount = tab === 'saved' ? 0 : [filters.genre, filters.decade, filters.uploaded !== 'any', filters.free, filters.fits, filters.length !== (tabDefaults[tab]?.length ?? 'any') && tab !== 'free', filters.country !== (tabDefaults[tab]?.country ?? 'world') && tab !== 'free'].filter(Boolean).length;
    const heading = filters.q ? t('resultsFor', { q: filters.q }) : tab === 'saved' ? t('tab_saved') : t('popular');

    const card = (item: Item, index: number) => <Card key={item.source + item.id} item={item} plan={plan} t={t} nf={nf} lang={lang}
        selectable={tab === 'saved'} selected={!!item.saved && selected.includes(item.saved.id)} onSelect={() => item.saved && setSelected((s) => (s.includes(item.saved!.id) ? s.filter((x) => x !== item.saved!.id) : [...s, item.saved!.id]))}
        onOpen={() => setDrawer({ source: item.source, id: item.id, seed: item })} onSend={() => setSending(item)} onSave={() => void toggleSave(item)} delay={Math.min(index % 16, 12)} />;

    return <AppLayout frame="mediaLibrary"><Head title={t('title')} /><section className="ml" aria-busy={loading}>
        <header className="ml-head">
            <div className="ml-title"><span className="ml-title-icon"><StudioIcon name="library" /></span><div><h1>{t('title')}</h1>{tab === 'free' ? <p className="ml-free-note"><StudioIcon name="landmark" />{t('freeBanner')}</p> : <p>{t('subtitle')}</p>}</div></div>
            <div className="ml-head-actions">
                {(['todo', 'progress'] as const).map((s) => counts[s] > 0 && <ActionTooltip key={s} heading={t(s === 'todo' ? 'todoWaiting' : 'progressWaiting', { n: counts[s] })} label={t(s === 'todo' ? 'todoWaitingHint' : 'progressWaitingHint')}>
                    <button type="button" className={'ml-queue is-' + s + (tab === 'saved' && filters.status === s ? ' is-on' : '')} onClick={() => openStatus(s)}><i aria-hidden="true" /><span>{t('st_' + s)}</span><b>{counts[s]}</b></button>
                </ActionTooltip>)}
                <button type="button" className={'media-button ml-btn ml-saved-btn' + (tab === 'saved' ? ' is-on' : '')} onClick={() => switchTab(tab === 'saved' ? home : 'saved')}><StudioIcon name="bookmark" /><span>{t('saved')}</span>{counts.all > 0 && <b>{counts.all}</b>}</button>
            </div>
        </header>

        <form className="ml-search" role="search" onSubmit={(e) => { e.preventDefault(); submitSearch(); }}>
            <div className="ml-search-box">
                <StudioIcon name="search" />
                <input ref={searchRef} value={draft} onChange={(e) => setDraft(e.target.value)} onFocus={() => setRecentOpen(true)} onBlur={() => setTimeout(() => setRecentOpen(false), 150)}
                    placeholder={t('searchPlaceholder')} aria-label={t('search')} maxLength={300} enterKeyHint="search" />
                {draft ? <button type="button" className="ml-search-clear" aria-label={t('close')} onClick={() => { setDraft(''); if (filters.q) patch({ q: '' }); searchRef.current?.focus(); }}><StudioIcon name="close" /></button> : <kbd>/</kbd>}
                {tab !== 'free' && tab !== 'saved' && <div className="ml-source"><SelectField label={t('allSources')} value={filters.source} onChange={(source) => patch({ source })}
                    options={[{ value: 'all', label: t('allSources') }, { value: 'youtube', label: t('sourceYoutube') }, { value: 'archive', label: t('sourceArchive') }]} /></div>}
                {recentOpen && recent.length > 0 && !draft && <div className="ml-recent" onMouseDown={(e) => e.preventDefault()}>
                    <div><span>{t('recent')}</span><button type="button" onClick={() => { setRecent([]); writeRecent([]); }}>{t('clearRecent')}</button></div>
                    {recent.map((r) => <button type="button" key={r} onClick={() => { setDraft(r); submitSearch(r); }}><StudioIcon name="clock" />{r}</button>)}
                </div>}
            </div>
            <button type="submit" className="media-button primary ml-btn ml-search-go"><StudioIcon name="search" /><span>{t('search')}</span></button>
        </form>

        <nav className="ml-tabs" aria-label={t('title')}>
            {navTabs.map((key) => <button type="button" key={key} className={'ml-tab' + (key === tab ? ' is-on' : '')} aria-current={key === tab ? 'page' : undefined} onClick={() => switchTab(key)}>
                <StudioIcon name={TAB_ICON[key] ?? 'folder'} /><span>{t('tab_' + key)}</span>
            </button>)}
        </nav>

        {props.limited || feed?.limited ? <div className="ml-note is-amber"><StudioIcon name="hourglass" /><span>{t('limited')}</span></div> : null}

        {tab === 'saved' ? <div className="ml-filterbar">
            <div className="ml-segment" role="group">{(['all', 'todo', 'progress', 'done'] as const).map((s) => <button type="button" key={s} className={filters.status === s ? 'is-on' : ''} onClick={() => patch({ status: s })}>{t('st_' + s)}<b>{counts[s]}</b></button>)}</div>
            <Select icon="sort" label={t('sort')} value={filters.sort} onChange={(v) => patch({ sort: v })} options={['newest', 'title', 'length'].map((v) => ({ value: v, label: t(v === 'newest' ? 's_newest' : v === 'title' ? 's_title' : 's_length') }))} />
            {selected.length > 0 && <div className="ml-picked" role="group" aria-label={t('selectedCount', { n: selected.length })}>
                <span className="ml-picked-count"><StudioIcon name="check" />{selected.length}</span>
                {(['todo', 'progress', 'done'] as const).map((s) => <button type="button" key={s} className={'is-' + s} onClick={() => void bulk(s)}><i aria-hidden="true" />{t('st_' + s)}</button>)}
                <button type="button" className="is-icon is-danger" aria-label={t('remove')} title={t('remove')} onClick={() => void bulk('remove')}><StudioIcon name="trash" /></button>
                <button type="button" className="is-icon" aria-label={t('close')} title={t('close')} onClick={() => setSelected([])}><StudioIcon name="close" /></button>
            </div>}
        </div> : !notReady && <>
            <div className="ml-filter-toggle"><button type="button" className="media-button ml-btn" onClick={() => setSheet(true)}><StudioIcon name="filter" />{t('filters')}{filterCount > 0 && <b>{filterCount}</b>}</button>
                {filterCount > 0 && <button type="button" className="ml-link" onClick={clearFilters}>{t('clearFilters')}</button>}</div>
            {sheet && <div className="ml-sheet-backdrop" onClick={() => setSheet(false)} />}
            <div className={'ml-filterbar ml-filters' + (sheet ? ' is-open' : '')}>
                <div className="ml-sheet-head"><strong>{t('filters')}</strong><button type="button" aria-label={t('close')} onClick={() => setSheet(false)}><StudioIcon name="close" /></button></div>
                {tab === 'free' ? <>
                    <Select icon="calendar" label={t('decade')} value={filters.decade} onChange={(v) => patch({ decade: v })} options={[{ value: '', label: t('anyDecade') }, ...DECADES.map((d) => ({ value: d, label: d + 's' }))]} />
                    <Select icon="layers" label={t('genre')} value={filters.genre} onChange={(v) => patch({ genre: v })} options={[{ value: '', label: t('anyGenre') }, ...FREE_GENRES.map((g) => ({ value: g, label: g }))]} />
                    <Select icon="sort" label={t('sort')} value={filters.sort} onChange={(v) => patch({ sort: v })} options={[{ value: 'views', label: t('s_downloads') }, { value: 'newest', label: t('s_newest') }, { value: 'title', label: t('s_title') }]} />
                    <Toggle on={filters.fits} onClick={() => patch({ fits: !filters.fits })} icon="check" label={t('fitsMine')} />
                </> : <>
                    <Select icon="globe" label={t('country')} value={filters.country} onChange={(v) => patch({ country: v })} options={COUNTRIES.map((c) => ({ value: c, label: t('c_' + c) }))} disabled={filters.source === 'archive'} />
                    <Select icon="clock" label={t('length')} value={filters.length} onChange={(v) => patch({ length: v })} options={LENGTHS.map((l) => ({ value: l, label: t('l_' + l) }))} disabled={tab === 'trending' && !filters.q} />
                    <Select icon="calendar" label={t('uploaded')} value={filters.uploaded} onChange={(v) => patch({ uploaded: v })} options={['any', 'today', 'week', 'month', 'year'].map((u) => ({ value: u, label: t('u_' + u) }))} />
                    <Select icon="sort" label={t('sort')} value={filters.sort} onChange={(v) => patch({ sort: v })} options={['relevance', 'views', 'newest', 'rated'].map((s) => ({ value: s, label: t('s_' + s) }))} />
                    <Toggle on={filters.fits} onClick={() => patch({ fits: !filters.fits })} icon="check" label={t('fitsMine')} />
                    <Toggle on={filters.free} onClick={() => patch({ free: !filters.free })} icon="shield" label={t('freeReuse')} />
                    {filterCount > 0 && <button type="button" className="ml-link ml-clear-desktop" onClick={clearFilters}><StudioIcon name="filter-clear" />{t('clearFilters')}</button>}
                </>}
                {(tab === 'movies' || tab === 'series') && <div className="ml-chips">{GENRES.map((g) => <button type="button" key={g} className={filters.genre === g ? 'is-on' : ''} onClick={() => patch({ genre: filters.genre === g ? '' : g })}>{t('g_' + g)}</button>)}</div>}
                <button type="button" className="media-button primary ml-btn ml-sheet-apply" onClick={() => setSheet(false)}>{t('apply')}</button>
            </div>
        </>}

        {notReady ? <State icon="sparkles" title={t('notReadyTitle')} text={t('notReadyText')} action={tabs.includes('free') ? <button type="button" className="media-button primary ml-btn" onClick={() => switchTab('free')}><StudioIcon name="archive" />{t('openFree')}</button> : null} />
            : failed ? <State icon="alert" title={t('networkError')} text={t('error')} action={<button type="button" className="media-button primary ml-btn" onClick={() => void load()}><StudioIcon name="refresh" />{t('retry')}</button>} />
                : <>
                    {hot.length > 0 && !loading && <section className="ml-hot" aria-label={t('hotNow')}>
                        <div className="ml-section-head"><h2><StudioIcon name="flame" />{t('hotNow')}</h2><span>{tab === 'trending' && filters.country === 'world' ? t('worldMix') : tab === 'trending' ? t('c_' + filters.country) : t('tab_' + tab)}{feed?.stale ? ' · ' + t('limited').split('.')[0] : ''}</span><RailNav rail={hotRail} t={t} /></div>
                        <div className="ml-hot-row" ref={hotRail}>{hot.map((item, i) => <HotCard key={item.source + item.id} rank={i + 1} item={item} t={t} nf={nf} onOpen={() => setDrawer({ source: item.source, id: item.id, seed: item })} />)}</div>
                    </section>}
                    {picks.length > 0 && !loading && !filters.q && <section className="ml-picks">
                        <div className="ml-section-head"><h2><StudioIcon name="star" />{t('picks')}</h2><RailNav rail={pickRail} t={t} /></div>
                        <div className="ml-pick-row" ref={pickRail}>{picks.map((item) => <button type="button" key={item.source + item.id} className="ml-pick" onClick={() => setDrawer({ source: item.source, id: item.id, seed: item })}>
                            <span className="ml-pick-thumb">{item.thumbnail && <img src={item.thumbnail} alt="" loading="lazy" />}<em>{item.label || t('pick')}</em></span>
                            <span className="ml-pick-text"><strong>{item.title}</strong><small>{item.channel}{item.duration ? ' · ' + clock(item.duration) : ''}</small></span>
                        </button>)}</div>
                    </section>}
                    {filters.q ? <div className="ml-query" role="status">
                        <i className={'ml-query-dot ' + (loading ? 'is-wait' : shown.length > 0 ? 'is-ok' : 'is-none')} aria-hidden="true" />
                        <span className="ml-query-text" title={filters.q}>{t('resultsFor', { q: filters.q })}</span>
                        <button type="button" className="ml-query-clear" aria-label={t('clearSearch')} title={t('clearSearch')} onClick={() => { setDraft(''); patch({ q: '' }); }}><StudioIcon name="close" /></button>
                    </div> : <div className="ml-section-head ml-grid-head"><h2>{heading}</h2>{!loading && shown.length > 0 && <span>{t('showing', { count: shown.length })}</span>}</div>}
                    {loading ? <div className="ml-grid">{Array.from({ length: 8 }, (_, i) => <div className="ml-card is-skeleton" key={i}><div className="ml-thumb" /><div className="ml-body"><i /><i /><i /></div></div>)}</div>
                        : shown.length === 0 ? (tab === 'saved' ? <State icon="bookmark" title={t('nothingHere')} text={t('savedEmpty')} action={<button type="button" className="media-button primary ml-btn" onClick={() => switchTab(home)}><StudioIcon name="search" />{t('browseLibrary')}</button>} />
                            : <div className="ml-empty-art"><img src={emptyArt} alt={filters.q ? t('noResults', { q: filters.q }) : t('nothingHere')} width={400} height={300} /></div>)
                            : <div className="ml-grid">{shown.map(card)}</div>}
                    {more && <div className="ml-loading-more" role="status"><span className="ml-spinner" aria-hidden="true" />{t('loading')}<span className="ml-dots" aria-hidden="true"><i /><i /><i /></span></div>}
                    <div ref={sentinel} className="ml-sentinel" />
                    {!loading && feed?.next && !more && <div className="ml-more"><button type="button" className="media-button ml-btn" onClick={() => void load(feed.next!)}>{t('loadMore')}</button></div>}
                    {!loading && !feed?.next && shown.length > 0 && <p className="ml-end">{t('endOfList')}</p>}
                </>}


        {drawer && <Drawer key={drawer.source + drawer.id} target={drawer} plan={plan} endpoints={endpoints} t={t} nf={nf} lang={lang}
            related={[...(feed?.hot ?? []), ...items].filter((i) => !(i.source === drawer.source && i.id === drawer.id)).slice(0, 6)}
            onClose={() => setDrawer(null)} onOpen={(i) => setDrawer({ source: i.source, id: i.id, seed: i })} onSend={(i) => setSending(i)} onSave={toggleSave}
            onNote={(saved) => { if (tab === 'saved') setItems((list) => list.map((i) => (i.saved?.id === saved.id ? { ...i, saved } : i))); }}
            onCounts={setCounts} />}
        {sending && <SendDialog item={sending} plan={plan} endpoints={endpoints} t={t} onClose={() => setSending(null)} />}
    </section></AppLayout>;
}

type T = (key: string, vars?: Record<string, string | number>) => string;

function Select({ icon, label, value, options, onChange, disabled = false }: { icon: IconName; label: string; value: string; options: { value: string; label: string }[]; onChange: (v: string) => void; disabled?: boolean }) {
    // The app's own dropdown (same as New Project and All Projects), with the field icon in front.
    return <div className={'ml-select' + (disabled ? ' is-disabled' : '')} title={label}><StudioIcon name={icon} /><SelectField label={label} value={value} onChange={onChange} options={options} disabled={disabled} /></div>;
}
/** Previous / next arrows for a horizontal row (its scrollbar is hidden); each hides at its end. */
function RailNav({ rail, t }: { rail: RefObject<HTMLDivElement | null>; t: T }) {
    const [edge, setEdge] = useState({ start: true, end: true });
    useEffect(() => {
        const node = rail.current;
        if (!node) return;
        const update = () => setEdge({ start: node.scrollLeft <= 4, end: node.scrollLeft + node.clientWidth >= node.scrollWidth - 4 });
        update();
        node.addEventListener('scroll', update, { passive: true });
        const observer = new ResizeObserver(update);
        observer.observe(node);
        return () => { node.removeEventListener('scroll', update); observer.disconnect(); };
    }, [rail]);
    if (edge.start && edge.end) return null;
    const go = (dir: number) => rail.current?.scrollBy({ left: dir * rail.current.clientWidth * 0.9, behavior: 'smooth' });
    return <span className="ml-rail-nav">
        <button type="button" aria-label={t('previous')} disabled={edge.start} onClick={() => go(-1)}><StudioIcon name="chevron" /></button>
        <button type="button" aria-label={t('next')} disabled={edge.end} onClick={() => go(1)}><StudioIcon name="chevron" /></button>
    </span>;
}
function Toggle({ on, onClick, icon, label }: { on: boolean; onClick: () => void; icon: IconName; label: string }) {
    return <button type="button" className={'ml-toggle' + (on ? ' is-on' : '')} aria-pressed={on} onClick={onClick}><StudioIcon name={icon} />{label}</button>;
}
function State({ icon, title, text, action }: { icon: IconName; title: string; text: string; action?: ReactNode }) {
    return <div className="ml-state"><span><StudioIcon name={icon} /></span><h3>{title}</h3><p>{text}</p>{action}</div>;
}

function ago(iso: string | null, t: T) {
    if (!iso) return '';
    const s = Math.max(0, (Date.now() - Date.parse(iso)) / 1000);
    if (s < 3600) return t('agoMinute', { n: Math.max(1, Math.floor(s / 60)) });
    if (s < 86400) return t('agoHour', { n: Math.floor(s / 3600) });
    if (s < 604800) return t('agoDay', { n: Math.floor(s / 86400) });
    if (s < 2629800) return t('agoWeek', { n: Math.floor(s / 604800) });
    if (s < 31557600) return t('agoMonth', { n: Math.floor(s / 2629800) });
    return t('agoYear', { n: Math.floor(s / 31557600) });
}
function planLine(item: Item, plan: Plan, t: T): { tone: 'ok' | 'warn' | 'bad'; text: string } {
    if (plan.testing) return { tone: 'ok', text: t('fits') };
    if (!plan.active) return { tone: 'bad', text: t('noPlan') };
    if (fitsAny(plan, item.duration)) return { tone: 'ok', text: t('fits') };
    const reasons = WORKFLOWS.map((wf) => [wf, blockerFor(plan, wf, item.duration)] as const);
    const minutesShort = reasons.find(([, r]) => r === 'no_minutes');
    if (minutesShort) { const r = plan.workflows[minutesShort[0]]; return { tone: 'warn', text: t('needsMin', { need: minutes(item.duration), left: minutes(r.available ?? 0) }) }; }
    const long = reasons.find(([, r]) => r === 'too_long');
    if (long) return { tone: 'bad', text: t('tooLong', { max: minutes(plan.workflows[long[0]].max ?? 0) }) };
    return { tone: 'bad', text: t('notInPlan', { workflow: t('wf_movie') }) };
}
const meta = (item: Item, t: T, nf: Intl.NumberFormat) => [item.views ? t(item.source === 'archive' ? 'downloads' : 'views', { n: nf.format(item.views) }) : '', item.source === 'youtube' ? ago(item.published_at, t) : item.published_at?.slice(0, 4) ?? ''].filter(Boolean).join(' · ');

function Badges({ item, t }: { item: Item; t: T }) {
    return <span className="ml-badges">
        {item.live && <em className="is-live">{item.live === 'live' ? t('liveBadge') : t('upcoming')}</em>}
        {item.license === 'cc' && <em className="is-cc">{t('cc')}</em>}
        {item.license === 'public_domain' && <em className="is-pd">{t('publicDomain')}</em>}
        {item.project && <em className="is-made"><StudioIcon name="check" />{t('made')}</em>}
    </span>;
}

function Card({ item, plan, t, nf, onOpen, onSend, onSave, selectable, selected, onSelect, delay }: { item: Item; plan: Plan; t: T; nf: Intl.NumberFormat; lang: string; onOpen: () => void; onSend: () => void; onSave: () => void; selectable: boolean; selected: boolean; onSelect: () => void; delay: number }) {
    const line = planLine(item, plan, t);
    const [broken, setBroken] = useState(false);
    return <article className={'ml-card' + (selected ? ' is-selected' : '')} style={{ animationDelay: delay * 25 + 'ms' }}>
        <div className="ml-thumb" onClick={onOpen}>
            {item.thumbnail && !broken ? <img src={item.thumbnail} alt="" loading="lazy" onError={() => setBroken(true)} /> : <span className="ml-thumb-empty"><StudioIcon name={item.source === 'archive' ? 'archive' : 'youtube'} /></span>}
            <Badges item={item} t={t} />
            {item.duration > 0 && <span className="ml-duration">{clock(item.duration)}</span>}
            <span className="ml-hover" onClick={(e) => e.stopPropagation()}>
                <button type="button" className="is-preview" onClick={onOpen} aria-label={t('preview')} title={t('preview')}><StudioIcon name="play" /></button>
                <button type="button" className="is-send" onClick={onSend} disabled={!!item.live}><StudioIcon name="send-to" />{t('send')}</button>
            </span>
        </div>
        <button type="button" className={'ml-bookmark' + (item.saved ? ' is-on' : '')} aria-pressed={!!item.saved} aria-label={item.saved ? t('unsave') : t('save')} title={item.saved ? t('unsave') : t('save')} onClick={onSave}><StudioIcon name="bookmark" /></button>
        {selectable && item.saved && <label className="ml-check" title={t('selectedCount', { n: 1 })}><input type="checkbox" checked={selected} onChange={onSelect} /><span /></label>}
        <div className="ml-body" onClick={onOpen}>
            <h3 title={item.title}>{item.title}</h3>
            <p className="ml-channel">{item.source === 'archive' ? <StudioIcon name="archive" /> : <StudioIcon name="youtube" />}<span>{item.channel}</span></p>
            {meta(item, t, nf) && <p className="ml-meta">{meta(item, t, nf)}</p>}
            <div className="ml-card-foot">
                <span className={'ml-fit is-' + line.tone}><i />{line.text}</span>
                {item.saved && <span className={'ml-status is-' + item.saved.status}>{t('st_' + item.saved.status)}</span>}
            </div>
        </div>
    </article>;
}

function HotCard({ item, rank, t, nf, onOpen }: { item: Item; rank: number; t: T; nf: Intl.NumberFormat; onOpen: () => void }) {
    return <button type="button" className="ml-hot-card" onClick={onOpen}>
        <span className="ml-hot-thumb">{item.thumbnail && <img src={item.thumbnail} alt="" loading="lazy" />}<b>#{rank}</b>{item.duration > 0 && <span className="ml-duration">{clock(item.duration)}</span>}<Badges item={item} t={t} /></span>
        <span className="ml-hot-text"><strong>{item.title}</strong><small>{item.channel}{item.views ? ' · ' + t(item.source === 'archive' ? 'downloads' : 'views', { n: nf.format(item.views) }) : ''}</small></span>
    </button>;
}

function Drawer({ target, plan, endpoints, t, nf, lang, related, onClose, onOpen, onSend, onSave, onNote, onCounts }: {
    target: { source: Source; id: string; seed?: Item }; plan: Plan; endpoints: Endpoints; t: T; nf: Intl.NumberFormat; lang: string; related: Item[];
    onClose: () => void; onOpen: (i: Item) => void; onSend: (i: Item) => void; onSave: (i: Item) => Promise<Item['saved']>; onNote: (saved: NonNullable<Item['saved']>) => void; onCounts: (c: Counts) => void;
}) {
    const toast = useToast();
    const [video, setVideo] = useState<Item | null>(target.seed ?? null);
    const [state, setState] = useState<'loading' | 'ready' | 'missing' | 'error'>('loading');
    const [playing, setPlaying] = useState(false);
    const [expanded, setExpanded] = useState(false);
    const [note, setNote] = useState('');
    const [noteState, setNoteState] = useState<'' | 'saving' | 'saved'>('');
    const panel = useRef<HTMLDivElement>(null);
    const noteTimer = useRef<ReturnType<typeof setTimeout>>(undefined);

    const fetchVideo = useCallback(async () => {
        setState('loading');
        try {
            const res = await mediaApi<{ video: Item }>(endpoints.video.replace('SOURCE', target.source).replace('ID', encodeURIComponent(target.id)), 'GET');
            setVideo(res.video); setNote(res.video.saved?.note ?? ''); setState('ready');
        } catch (error) { setState(error instanceof MediaApiError && error.status === 404 ? 'missing' : 'error'); }
    }, [endpoints.video, target.source, target.id]);
    useEffect(() => { void fetchVideo(); }, [fetchVideo]);
    const closeRef = useRef(onClose);
    closeRef.current = onClose;
    useEffect(() => {
        const previous = document.activeElement as HTMLElement | null;
        panel.current?.focus();
        document.body.classList.add('ml-lock');
        // Escape closes the drawer unless the send dialog (a modal <dialog>) is on top.
        const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape' && !document.querySelector('dialog[open]')) closeRef.current(); };
        window.addEventListener('keydown', onKey);
        return () => { document.body.classList.remove('ml-lock'); window.removeEventListener('keydown', onKey); previous?.focus?.(); };
    }, []);

    async function save() { if (!video) return; const saved = await onSave(video); setVideo({ ...video, saved: saved ?? null }); if (!saved) setNote(''); }
    async function setStatus(status: Status) {
        if (!video?.saved) return;
        const saved = { ...video.saved, status, note };
        setVideo({ ...video, saved });
        try { const res = await mediaApi<{ counts: Counts }>(endpoints.saved, 'PATCH', { ids: [video.saved.id], status }); onCounts(res.counts); onNote(saved); } catch { toast.error(t('error')); }
    }
    function changeNote(value: string) {
        setNote(value); setNoteState('saving');
        clearTimeout(noteTimer.current);
        const id = video?.saved?.id; if (!id) return;
        noteTimer.current = setTimeout(async () => {
            try { await mediaApi(endpoints.saved, 'PATCH', { ids: [id], note: value }); setNoteState('saved'); if (video?.saved) onNote({ ...video.saved, note: value }); } catch { setNoteState(''); toast.error(t('error')); }
        }, 700);
    }
    useEffect(() => () => clearTimeout(noteTimer.current), []);
    async function copy() { if (!video) return; try { await navigator.clipboard.writeText(video.url); toast.success(t('copied')); } catch { toast.error(t('error')); } }

    const embed = target.source === 'youtube' ? 'https://www.youtube-nocookie.com/embed/' + target.id + '?autoplay=1&rel=0&modestbranding=1' : 'https://archive.org/embed/' + target.id;
    const description = video?.description ?? '';
    return <div className="ml-drawer-wrap" role="presentation">
        <div className="ml-drawer-backdrop" onClick={onClose} />
        <div className="ml-drawer" role="dialog" aria-modal="true" aria-label={video?.title ?? t('preview')} tabIndex={-1} ref={panel}>
            <div className="ml-drawer-top"><span>{target.source === 'archive' ? <><StudioIcon name="archive" />Internet Archive</> : <><StudioIcon name="youtube" />YouTube</>}</span>
                <button type="button" className="ml-icon-btn" aria-label={t('close')} onClick={onClose}><StudioIcon name="close" /></button></div>
            <div className="ml-player">
                {playing ? <iframe src={embed} title={video?.title ?? ''} allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowFullScreen referrerPolicy="strict-origin-when-cross-origin" />
                    : <button type="button" className="ml-player-poster" onClick={() => setPlaying(true)} disabled={state === 'missing'}>
                        {video?.thumbnail && <img src={video.thumbnail} alt="" />}<span className="ml-play"><StudioIcon name="play" /></span>{video && video.duration > 0 && <span className="ml-duration">{clock(video.duration)}</span>}
                    </button>}
            </div>
            <div className="ml-drawer-body">
                {state === 'missing' ? <State icon="ban" title={t('unavailable')} text={t('noResultsHint')} />
                    : state === 'error' && !video ? <State icon="alert" title={t('networkError')} text={t('error')} action={<button type="button" className="media-button primary ml-btn" onClick={() => void fetchVideo()}><StudioIcon name="refresh" />{t('retry')}</button>} />
                        : !video ? <div className="ml-drawer-skeleton"><i /><i /><i /></div>
                            : <>
                                <h2>{video.title}</h2>
                                <p className="ml-drawer-meta"><span>{video.channel}</span>{video.views > 0 && <span>{t(video.source === 'archive' ? 'downloads' : 'views', { n: nf.format(video.views) })}</span>}{video.likes > 0 && <span>{t('likes', { n: nf.format(video.likes) })}</span>}
                                    {video.published_at && <span>{video.source === 'archive' ? video.published_at.slice(0, 4) : new Date(video.published_at).toLocaleDateString(lang, { year: 'numeric', month: 'short', day: 'numeric' })}</span>}</p>
                                <Badges item={video} t={t} />
                                <div className="ml-drawer-actions">
                                    <button type="button" className="media-button primary ml-btn" onClick={() => onSend(video)} disabled={!!video.live || state !== 'ready'} title={video.live ? t('liveHint') : undefined}><StudioIcon name="send-to" />{t('send')}</button>
                                    <button type="button" className={'media-button ml-btn' + (video.saved ? ' is-on' : '')} onClick={() => void save()}><StudioIcon name="bookmark" />{video.saved ? t('unsave') : t('save')}</button>
                                    <a className="media-button ml-btn ml-square" href={video.url} target="_blank" rel="noopener noreferrer" title={t('openSource', { site: video.source === 'archive' ? 'archive.org' : 'YouTube' })}><StudioIcon name="external" /></a>
                                    <button type="button" className="media-button ml-btn ml-square" onClick={() => void copy()} title={t('copyLink')}><StudioIcon name="link" /></button>
                                </div>
                                {video.live && <div className="ml-note is-amber"><StudioIcon name="clock" /><span>{t('liveHint')}</span></div>}
                                {video.project && <div className="ml-note is-mint"><StudioIcon name="check" /><span>{t('alreadyMade')}</span><Link href={endpoints.project.replace('ID', String(video.project))}>{t('openProject')}</Link></div>}

                                <section className="ml-panel"><h3>{t('canDo')}</h3>
                                    <ul className="ml-plan-table">{WORKFLOWS.filter((wf) => plan.workflows[wf]?.access !== 'hidden').map((wf) => { const b = plan.testing ? null : blockerFor(plan, wf, video.duration); const r = plan.workflows[wf]; return <li key={wf} className={b ? 'is-blocked' : 'is-ok'}>
                                        <StudioIcon name={WF_ICON[wf]} /><span>{t('wf_' + wf)}</span>
                                        <em>{b === null ? (r.available !== null && !plan.testing ? t('fitsUses', { need: minutes(video.duration), left: minutes(r.available) }) : t('fitsShort')) : b === 'too_long' ? t('tooLong', { max: minutes(r.max ?? 0) }) : b === 'no_minutes' ? t('needsMin', { need: minutes(video.duration), left: minutes(r.available ?? 0) }) : b === 'no_plan' ? t('noPlan') : t('notInPlan', { workflow: '' }).trim()}</em>
                                        {b === 'no_minutes' && <Link href={endpoints.billing}>{t('buyMinutes')}</Link>}{(b === 'not_included' || b === 'too_long') && <Link href={endpoints.plan}>{t('upgrade')}</Link>}{b === 'no_plan' && <Link href={endpoints.plan}>{t('viewPlans')}</Link>}
                                    </li>; })}</ul>
                                    <p className="ml-license"><StudioIcon name="shield" />{t('lic_' + video.license)}</p>
                                </section>

                                {video.saved && <section className="ml-panel"><h3>{t('todoTitle')}</h3>
                                    <div className="ml-segment is-wide" role="group">{(['todo', 'progress', 'done'] as const).map((s) => <button type="button" key={s} className={video.saved!.status === s ? 'is-on' : ''} onClick={() => void setStatus(s)}>{t('st_' + s)}</button>)}</div>
                                    <label className="ml-note-field"><span>{t('note')}{noteState === 'saved' && <em><StudioIcon name="check" />{t('noteSaved')}</em>}</span>
                                        <textarea value={note} maxLength={500} rows={2} placeholder={t('notePlaceholder')} onChange={(e) => changeNote(e.target.value)} /></label>
                                </section>}

                                {description && <section className="ml-panel"><h3>{t('description')}</h3>
                                    <p className={'ml-description' + (expanded ? ' is-open' : '')} dir="auto">{description}</p>
                                    {description.length > 220 && <button type="button" className="ml-link" onClick={() => setExpanded(!expanded)}>{expanded ? t('showLess') : t('showMore')}</button>}
                                </section>}

                                {related.length > 0 && <section className="ml-panel"><h3>{t('moreLike')}</h3>
                                    <div className="ml-related">{related.map((r) => <button type="button" key={r.source + r.id} onClick={() => onOpen(r)}>
                                        <span>{r.thumbnail && <img src={r.thumbnail} alt="" loading="lazy" />}{r.duration > 0 && <em>{clock(r.duration)}</em>}</span><strong>{r.title}</strong></button>)}</div>
                                </section>}
                            </>}
            </div>
        </div>
    </div>;
}

function SendDialog({ item, plan, endpoints, t, onClose }: { item: Item; plan: Plan; endpoints: Endpoints; t: T; onClose: () => void }) {
    const toast = useToast();
    const status = (wf: Workflow) => (plan.testing ? null : blockerFor(plan, wf, item.duration));
    // Workflows the plan hides are not offered at all; locked ones show with an upgrade note.
    const offered = WORKFLOWS.filter((wf) => plan.workflows[wf]?.access !== 'hidden');
    const [choice, setChoice] = useState<Workflow | null>(() => offered.find((wf) => status(wf) === null) ?? null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const rule = choice ? plan.workflows[choice] : null;

    async function go() {
        if (!choice || busy) return;
        setBusy(true); setError('');
        try {
            const res = await mediaApi<{ project: number; redirect: string }>(endpoints.send, 'POST', { source: item.source, id: item.id, workflow: choice });
            toast.success(t('importing'));
            router.visit(res.redirect);
        } catch (failure) {
            const fields = failure instanceof MediaApiError ? failure.fields : {};
            setError(Object.values(fields)[0]?.[0] ?? (failure instanceof MediaApiError && failure.code === 'library_limit' ? t('limited') : failure instanceof MediaApiError && failure.code === 'library_youtube_coming_soon' ? t('youtubeSoon') : t('error')));
            setBusy(false);
        }
    }
    return <MediaDialog open title={t('sendTitle')} onClose={() => !busy && onClose()} className="ml-send" headerIcon="send-to" animated>
        <div className="ml-send-video">{item.thumbnail && <img src={item.thumbnail} alt="" />}<div><strong>{item.title}</strong><small>{item.channel}{item.duration ? ' · ' + clock(item.duration) : ''}</small></div></div>
        <p className="ml-send-label">{t('chooseWhat')}</p>
        <div className="ml-wf-grid">{offered.map((wf) => { const b = status(wf); const r = plan.workflows[wf]; return <button type="button" key={wf} className={'ml-wf' + (choice === wf ? ' is-on' : '') + (b ? ' is-blocked' : '')} disabled={!!b} onClick={() => setChoice(wf)} aria-pressed={choice === wf}>
            <span className="ml-wf-icon"><StudioIcon name={WF_ICON[wf]} /></span><span className="ml-wf-text"><strong>{t('wf_' + wf)}</strong>
            <small>{b === null ? t('fitsShort') : b === 'not_included' ? <><StudioIcon name="lock" />{t('pro')}</> : b === 'too_long' ? t('tooLong', { max: minutes(r.max ?? 0) }) : b === 'no_minutes' ? t('needsMin', { need: minutes(item.duration), left: minutes(r.available ?? 0) }) : t('noPlan')}</small></span>{choice === wf && <span className="ml-wf-check"><StudioIcon name="check" /></span>}
        </button>; })}</div>
        {choice && <p className="ml-send-usage"><StudioIcon name="clock" />{rule && rule.available !== null && !plan.testing ? t('usage', { length: clock(item.duration), need: minutes(item.duration), workflow: t('wf_' + choice), left: minutes(rule.available) }) : t('usageUnlimited', { length: clock(item.duration) })}</p>}
        {!choice && (() => {
            // Buying minutes only helps when some workflow is short of minutes; otherwise the plan must change.
            const minutesHelp = plan.active && offered.some((wf) => status(wf) === 'no_minutes');
            return <div className="ml-note is-amber"><StudioIcon name="lock" /><span>{!plan.active ? t('noPlan') : t('nothingFits')}</span>
                <Link href={minutesHelp ? endpoints.billing : endpoints.plan}>{!plan.active ? t('viewPlans') : minutesHelp ? t('buyMinutes') : t('upgrade')}</Link></div>;
        })()}
        {item.project && <div className="ml-note is-mint"><StudioIcon name="info" /><span>{t('alreadyMade')}</span><Link href={endpoints.project.replace('ID', String(item.project))}>{t('openProject')}</Link></div>}
        {error && <div className="ml-note is-red" role="alert"><StudioIcon name="alert" /><span>{error}</span></div>}
        <div className="ml-send-actions"><button type="button" className="media-button ml-btn" onClick={onClose} disabled={busy}>{t('cancel')}</button>
            <button type="button" className="media-button primary ml-btn" onClick={() => void go()} disabled={!choice || busy}>{busy ? <StudioIcon name="loader" className="is-spin" /> : <StudioIcon name="arrow" />}{t('continue')}</button></div>
    </MediaDialog>;
}
