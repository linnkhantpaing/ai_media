import { useEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { ActionTooltip } from '@/components/action-tooltip';
import { StudioIcon, type IconName } from '@/components/studio-icon';
import { SelectField } from '@/components/media-workflow';
import { formatBytes, formatTime } from '@/lib/media-api';
import { useShortsText } from '@/lib/shorts-i18n';
import type { CaptionStyle, MediaProject, MediaSettings, ShortBeat, ShortClip } from '@/types/media';
import '../../css/shorts.css';

/**
 * Shorts Maker UI pieces used inside Recap Studio: the caption-style stage (the same look the
 * export burns in), the setup options, the clip review and the exported clips.
 */
export const captionStyles: CaptionStyle[] = ['pop', 'karaoke', 'bounce', 'neon', 'marker', 'typewriter', 'comic', 'minimal'];
const swatches = ['#FFD400', '#00E5A0', '#38BDF8', '#FF4D8D', '#A78BFA', '#FF7A1A', '#FFFFFF', '#FF3B3B'];
const positions = { upper: 34, middle: 64, lower: 78 } as const;

type StageProps = { style: CaptionStyle; color: string; words: string[]; active: number; keyWord?: string; title?: string; showTitle?: boolean; showWords?: boolean;
    position?: keyof typeof positions; size?: number; upper?: boolean; progress?: number; beat?: number; children?: ReactNode; className?: string };

/** Phone-shaped 9:16 stage that draws the title, the active caption beat and the progress bar. */
export function CaptionStage({ style, color, words, active, keyWord = '', title, showTitle = true, showWords = true, position = 'middle', size = 1, upper = true, progress = 0, beat = 0, children, className = '' }: StageProps) {
    const caps = (text: string) => (upper && style !== 'minimal' ? text.toUpperCase() : text);
    const key = keyWord.trim().toLowerCase();
    const clean = (word: string) => word.toLowerCase().replace(/[.,!?…:;"']/g, '');
    return <div className={'sc-stage is-' + style + ' ' + className} style={{ '--sc-accent': color, '--sc-size': size, '--sc-top': positions[position] + '%' } as CSSProperties}>
        {children}
        <i className="sc-bar" style={{ width: Math.max(0, Math.min(100, progress * 100)) + '%' }} />
        {showTitle && title && <div className="sc-title"><span>{caps(title)}</span></div>}
        {showWords && words.length > 0 && <div className={'sc-line' + (style === 'comic' ? (beat % 2 ? ' is-tilt-right' : ' is-tilt-left') : '')} key={beat}>
            {words.map((word, i) => <span key={i} className={'sc-word ' + (i < active ? 'is-past' : i === active ? 'is-active' : 'is-future') + (key && clean(word) === clean(key) ? ' is-key' : '')}>{caps(word)}</span>)}
        </div>}
    </div>;
}

/** Loops a sample sentence word by word so every style can be seen moving. */
function useDemo(words: string[], speed = 520, perLine = 3) {
    const [step, setStep] = useState(0);
    useEffect(() => { const timer = setInterval(() => setStep((value) => value + 1), speed); return () => clearInterval(timer); }, [speed]);
    const lines = Math.max(1, Math.ceil(words.length / perLine));
    const total = lines * (perLine + 1);
    const position = step % total;
    const line = Math.floor(position / (perLine + 1));
    const active = position % (perLine + 1);
    return { words: words.slice(line * perLine, line * perLine + perLine), active, beat: line, progress: position / total };
}

function DemoStage({ style, settings, compact = false }: { style: CaptionStyle; settings: MediaSettings; compact?: boolean }) {
    const t = useShortsText();
    const sample = useMemo(() => t('sampleWords').split(' '), [t]);
    const demo = useDemo(compact ? sample.slice(0, 4) : sample, 520, compact ? 2 : 3);
    // The compact chip is a small landscape swatch: only the animated words, no title or bar.
    return <CaptionStage style={style} color={settings.caption_color ?? '#FFD400'} words={demo.words} active={demo.active} beat={demo.beat} progress={compact ? 0 : demo.progress}
        keyWord={sample[2]} title={t('sampleTitle')} showTitle={!compact && settings.caption_title !== false} showWords={compact || settings.caption_words !== false}
        position={compact ? 'middle' : settings.caption_position ?? 'middle'} size={compact ? 1 : settings.caption_size ?? 1} upper={settings.caption_case !== 'normal'} className={compact ? 'is-chip' : ''}>
        <div className="sc-demo-bg" />
        {!compact && settings.shorts_cover && <i className="sc-cover" style={{ top: (settings.cover_top ?? 0.78) * 100 + '%', height: (settings.cover_height ?? 0.16) * 100 + '%' }} />}
    </CaptionStage>;
}

type Change = <K extends keyof MediaSettings>(key: K, value: MediaSettings[K]) => void;

export function ShortsOptions({ settings, change, disabled, languages }: { settings: MediaSettings; change: Change; disabled: boolean; languages: { value: string; label: string }[] }) {
    const t = useShortsText();
    const count = settings.shorts_count ?? 1;
    const style = settings.caption_style ?? 'pop';
    const row = (icon: IconName, label: string, content: ReactNode, extra = '') => <div className={'source-option-row sh-row ' + extra}><div className="source-row-label"><StudioIcon name={icon} />{label}</div>{content}</div>;
    const chips = <K extends keyof MediaSettings>(key: K, options: [string, string, string?][]) => <div className="sh-chips" role="group">{options.map(([value, label, hint]) => <button type="button" key={value} disabled={disabled} aria-pressed={settings[key] === value} className={settings[key] === value ? 'is-selected' : ''} onClick={() => change(key, value as MediaSettings[K])}><strong>{label}</strong>{hint && <small>{hint}</small>}</button>)}</div>;
    const toggle = (key: 'caption_title' | 'caption_words' | 'shorts_cover', label: string, hint: string, on = settings[key] !== false) => <label className={'sh-toggle' + (on ? ' is-on' : '')}><input type="checkbox" role="switch" disabled={disabled} checked={on} onChange={(event) => change(key, event.target.checked)} /><span><strong>{label}</strong><small>{hint}</small></span></label>;
    return <div className="sh-options">
        <p className="sh-intro"><StudioIcon name="sparkles" />{t('shortsHint')}</p>
        <div className="sh-pair">
            {row('layers', t('count'), <div className="sh-stepper"><button type="button" disabled={disabled || count <= 1} aria-label="−" onClick={() => change('shorts_count', count - 1)}>−</button><strong>{count}</strong><button type="button" disabled={disabled || count >= 5} aria-label="+" onClick={() => change('shorts_count', count + 1)}>+</button></div>, 'is-inline')}
            {row('clock', t('length'), chips('shorts_length', [['short', t('len_short'), t('lenShortHint')], ['medium', t('len_medium'), t('lenMediumHint')], ['long', t('len_long'), t('lenLongHint')]]), 'is-inline is-length')}
        </div>
        {row('captions', t('captionStyle'), <div className="sh-style-grid" role="radiogroup" aria-label={t('captionStyle')}>{captionStyles.map((value) => <button type="button" role="radio" key={value} aria-checked={style === value} disabled={disabled} className={'sh-style-card' + (style === value ? ' is-selected' : '')} onClick={() => change('caption_style', value)}><DemoStage style={value} settings={settings} compact /><span>{t('style_' + value)}{style === value && <StudioIcon name="check" />}</span></button>)}</div>, 'is-stack')}
        <div className="sh-design">
            <div className="sh-live"><DemoStage style={style} settings={settings} /></div>
            <div className="sh-design-controls">
                <div className="sh-field"><span>{t('highlight')}</span><div className="sh-swatches">{swatches.map((color) => <button type="button" key={color} disabled={disabled} aria-label={color} aria-pressed={(settings.caption_color ?? '').toUpperCase() === color} className={(settings.caption_color ?? '').toUpperCase() === color ? 'is-selected' : ''} style={{ background: color }} onClick={() => change('caption_color', color)} />)}<label className="sh-custom-color" title={t('custom')}><input type="color" disabled={disabled} value={settings.caption_color ?? '#FFD400'} onChange={(event) => change('caption_color', event.target.value.toUpperCase())} /><StudioIcon name="edit" /></label></div></div>
                <div className="sh-field"><span>{t('captionLang')}</span><SelectField label={t('captionLang')} value={settings.caption_lang ?? 'original'} disabled={disabled} options={[{ value: 'original', label: t('original') }, ...languages]} onChange={(value) => change('caption_lang', value)} /></div>
                <div className="sh-field"><span>{t('position')}</span>{chips('caption_position', [['upper', t('pos_upper')], ['middle', t('pos_middle')], ['lower', t('pos_lower')]])}</div>
                <label className="sh-field sh-range"><span>{t('size')}<b>{Math.round((settings.caption_size ?? 1) * 100)}%</b></span><input type="range" min={0.7} max={1.4} step={0.05} disabled={disabled} value={settings.caption_size ?? 1} onChange={(event) => change('caption_size', Number(event.target.value))} /></label>
                <div className="sh-toggles">{toggle('caption_title', t('titleOn'), t('titleOnHint'))}{toggle('caption_words', t('wordsOn'), t('wordsOnHint'))}<label className={'sh-toggle' + (settings.caption_case !== 'normal' ? ' is-on' : '')}><input type="checkbox" role="switch" disabled={disabled} checked={settings.caption_case !== 'normal'} onChange={(event) => change('caption_case', event.target.checked ? 'upper' : 'normal')} /><span><strong>{t('upper')}</strong><small>ABC</small></span></label>{toggle('shorts_cover', t('cover'), t('coverHint'), !!settings.shorts_cover)}</div>
                {settings.shorts_cover && <label className="sh-field sh-range"><span>{t('coverArea')}<b>{Math.round((settings.cover_top ?? 0.78) * 100)}%</b></span><input type="range" min={0.5} max={0.92} step={0.01} disabled={disabled} value={settings.cover_top ?? 0.78} onChange={(event) => change('cover_top', Math.min(Number(event.target.value), 1 - (settings.cover_height ?? 0.16)))} /></label>}
            </div>
        </div>
        {row('monitor', t('framing'), chips('shorts_framing', [['smart', t('frame_smart'), t('frame_smartHint')], ['center', t('frame_center'), t('frame_centerHint')], ['blur', t('frame_blur'), t('frame_blurHint')]]), 'is-stack')}
    </div>;
}

/** Which beat and word are spoken at a time inside a clip. */
function speaking(beats: ShortBeat[], time: number): { beat: number; words: string[]; active: number; key: string } {
    const index = beats.findIndex((beat) => time >= beat.start && time < beat.end);
    if (index < 0) return { beat: -1, words: [], active: 0, key: '' };
    const beat = beats[index];
    const words = beat.text.split(/\s+/).filter(Boolean);
    const weights = words.map((word) => word.length + 2);
    const total = weights.reduce((a, b) => a + b, 0);
    let cursor = beat.start;
    let active = words.length - 1;
    for (let i = 0; i < words.length; i++) {
        cursor += (beat.end - beat.start) * weights[i] / total;
        if (time < cursor) { active = i; break; }
    }
    return { beat: index, words, active, key: beat.highlight ?? '' };
}

function ClipPreview({ project, clip, settings }: { project: MediaProject; clip: ShortClip; settings: MediaSettings }) {
    const t = useShortsText();
    const video = useRef<HTMLVideoElement>(null);
    const [time, setTime] = useState(clip.start);
    const [playing, setPlaying] = useState(false);
    useEffect(() => { const v = video.current; if (v && !playing) { v.currentTime = clip.start + 0.05; setTime(clip.start); } }, [clip.start]);
    useEffect(() => {
        if (!playing) return;
        let frame = 0;
        const tick = () => { const v = video.current; if (v) { if (v.currentTime >= clip.end) { v.pause(); v.currentTime = clip.start; setPlaying(false); setTime(clip.start); return; } setTime(v.currentTime); } frame = requestAnimationFrame(tick); };
        frame = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(frame);
    }, [playing, clip.start, clip.end]);
    async function toggle() { const v = video.current; if (!v) return; if (playing) { v.pause(); setPlaying(false); return; } if (v.currentTime < clip.start || v.currentTime >= clip.end) v.currentTime = clip.start; try { await v.play(); setPlaying(true); } catch { setPlaying(false); } }
    const now = speaking(clip.beats ?? [], time);
    const framing = settings.shorts_framing ?? 'smart';
    const focus = framing === 'smart' ? (clip.focus_x ?? 0.5) : 0.5;
    return <div className="sh-preview">
        <CaptionStage style={settings.caption_style ?? 'pop'} color={settings.caption_color ?? '#FFD400'} words={now.words} active={now.active} beat={now.beat} keyWord={now.key} title={clip.title}
            showTitle={settings.caption_title !== false} showWords={settings.caption_words !== false} position={settings.caption_position ?? 'middle'} size={settings.caption_size ?? 1}
            upper={settings.caption_case !== 'normal'} progress={(time - clip.start) / Math.max(0.1, clip.end - clip.start)}>
            {framing === 'blur' && project.metadata?.poster && <img className="sc-blur-bg" src={project.links.poster} alt="" />}
            <video ref={video} className={'sc-video is-' + framing} src={project.links.source + '#t=' + clip.start.toFixed(2)} poster={project.metadata?.poster ? project.links.poster : undefined} preload="metadata" playsInline style={{ objectPosition: focus * 100 + '% 50%' }} onClick={() => void toggle()} />
            {settings.shorts_cover && <i className="sc-cover" style={coverBand(settings, project, framing)} />}
        </CaptionStage>
        <button type="button" className={'sh-play' + (playing ? ' is-playing' : '')} aria-label={t(playing ? 'pause' : 'play')} onClick={() => void toggle()}><StudioIcon name={playing ? 'pause' : 'play'} /></button>
    </div>;
}

/** Where the blurred band over the source's own subtitles lands on the 9:16 canvas. */
function coverBand(settings: MediaSettings, project: MediaProject, framing: string): CSSProperties {
    const top = settings.cover_top ?? 0.78;
    const height = settings.cover_height ?? 0.16;
    if (framing !== 'blur') return { top: top * 100 + '%', height: height * 100 + '%' };
    const w = project.metadata?.width || 16;
    const h = project.metadata?.height || 9;
    const share = Math.min(1, (9 * h) / (16 * w));
    return { top: ((1 - share) / 2 + share * top) * 100 + '%', height: share * height * 100 + '%' };
}

const scoreTier = (score?: number | null) => (score == null ? 'none' : score >= 80 ? 'hot' : score >= 60 ? 'warm' : 'cool');

export function ShortsReview({ project, clips, settings, disabled, onChange, actions }: { project: MediaProject; clips: ShortClip[]; settings: MediaSettings; disabled: boolean; onChange: (next: ShortClip[]) => void; actions: ReactNode }) {
    const t = useShortsText();
    const [open, setOpen] = useState<string | null>(null);
    const duration = project.metadata?.duration ?? 0;
    const update = (index: number, patch: Partial<ShortClip>) => onChange(clips.map((clip, i) => (i === index ? { ...clip, ...patch } : clip)));
    const time = (value: number) => Math.max(0, Math.min(duration, Math.round(value * 10) / 10));
    const included = clips.filter((clip) => clip.included !== false).length;
    return <section className="sh-review">
        <p className="sh-status" role="status"><span className="sh-status-icon"><StudioIcon name="layers" /></span><strong>{t('selected', { count: included, total: clips.length })}</strong><small>{t('pickHint')}</small>{actions}</p>
        <div className="sh-clip-grid">{clips.map((clip, index) => {
            const off = clip.included === false;
            const length = clip.end - clip.start;
            const id = clip.scene_id ?? String(index);
            return <article key={id} className={'sh-clip' + (off ? ' is-off' : '')}>
                <ClipPreview project={project} clip={clip} settings={settings} />
                <div className="sh-clip-body">
                    <div className="sh-clip-top"><span className="sh-rank">#{index + 1}</span><ActionTooltip heading={t('score') + ': ' + (clip.score ?? '—') + ' / 100'} label={t('scoreHint')}><span tabIndex={0} className={'sh-score is-' + scoreTier(clip.score)} aria-label={t('score') + ' ' + (clip.score ?? '—')}><StudioIcon name="bolt" /><b>{clip.score ?? '—'}</b><i style={{ '--sh-score': (clip.score ?? 0) + '%' } as CSSProperties} /></span></ActionTooltip><span className="sh-length"><StudioIcon name="clock" />{Math.round(length)}s</span><label className={'sh-include' + (off ? '' : ' is-on')}><input type="checkbox" role="switch" checked={!off} disabled={disabled} onChange={(event) => update(index, { included: event.target.checked })} /><span>{t('include')}</span></label></div>
                    <label className="sh-input"><span>{t('title')}</span><input value={clip.title ?? ''} maxLength={80} disabled={disabled} onChange={(event) => update(index, { title: event.target.value, text: event.target.value })} /></label>
                    <div className="sh-times">
                        {(['start', 'end'] as const).map((edge) => <div className="sh-time" key={edge}><span>{t(edge)}</span><div><button type="button" disabled={disabled} onClick={() => update(index, { [edge]: time(clip[edge] - 0.5) })}>−</button><strong>{formatTime(clip[edge])}</strong><button type="button" disabled={disabled} onClick={() => update(index, { [edge]: time(clip[edge] + 0.5) })}>+</button></div></div>)}
                    </div>
                    {clip.hook && <p className="sh-hook"><StudioIcon name="sparkles" /><span><b>{t('why')}</b>{clip.hook}</span></p>}
                    <button type="button" className="sh-captions-toggle" aria-expanded={open === id} onClick={() => setOpen(open === id ? null : id)}><StudioIcon name="captions" />{t('editCaptions')} <small>({clip.beats?.length ?? 0})</small><StudioIcon name="chevron" /></button>
                    {open === id && <ol className="sh-beats">{(clip.beats ?? []).map((beat, b) => <li key={b}><small>{formatTime(beat.start)}</small><input value={beat.text} maxLength={80} disabled={disabled} aria-label={t('captions') + ' ' + (b + 1)} onChange={(event) => update(index, { beats: (clip.beats ?? []).map((item, j) => (j === b ? { ...item, text: event.target.value } : item)) })} /><input className="sh-key" value={beat.highlight ?? ''} maxLength={80} disabled={disabled} placeholder={t('keyword')} aria-label={t('keyword')} onChange={(event) => update(index, { beats: (clip.beats ?? []).map((item, j) => (j === b ? { ...item, highlight: event.target.value } : item)) })} /></li>)}</ol>}
                </div>
            </article>;
        })}</div>
    </section>;
}

export function ShortsResults({ project, actions }: { project: MediaProject; actions: ReactNode }) {
    const t = useShortsText();
    const clips = project.shorts ?? [];
    function downloadAll() { clips.forEach((clip, i) => setTimeout(() => { const a = document.createElement('a'); a.href = clip.download; a.download = ''; document.body.appendChild(a); a.click(); a.remove(); }, i * 700)); }
    return <section className="sh-results">
        <p className="sh-status" role="status"><span className="sh-status-icon"><StudioIcon name="check" /></span><strong>{t(clips.length === 1 ? 'readyOne' : 'readyTitle', { count: clips.length })}</strong><small>{t('readyHint')}</small>{clips.length > 1 && <button type="button" className="sh-status-action" onClick={downloadAll}><StudioIcon name="download" />{t('downloadAll')}</button>}{actions}</p>
        <div className="sh-result-grid">{clips.map((clip) => <article key={clip.index} className="sh-result">
            <div className="sh-result-video"><video controls playsInline preload="none" poster={clip.poster} src={clip.video} /></div>
            <div className="sh-result-body"><strong title={clip.title}>{clip.title || '#' + (clip.index + 1)}</strong><small><StudioIcon name="clock" />{formatTime(clip.duration)} · {clip.width}×{clip.height} · {formatBytes(clip.bytes)}</small><a className="media-button primary" href={clip.download}><StudioIcon name="download" />{t('download')}</a></div>
        </article>)}</div>
    </section>;
}
