import { Head, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { SelectField } from '@/components/media-workflow';
import { StudioIcon } from '@/components/studio-icon';
import AppLayout from '@/layouts/app-layout';
import { formatBytes, formatTime, mediaApi, MediaApiError } from '@/lib/media-api';
import { useToast } from '@/lib/toast';
import type { SharedData } from '@/types';
import '../../../css/brand.css';

type Track = { id: number; title: string; mood: string; duration: number; bytes: number; active: boolean; sort: number; url: string; created_at: string | null };
type Props = { tracks: Track[]; moods: string[]; endpoints: { upload: string; track: string } };

const text = {
    title: ['Background Music', 'နောက်ခံ တေးဂီတ', 'เพลงประกอบ'],
    hint: ['Tracks customers can put under their videos. Upload only music you have the right to use (for example royalty-free libraries). Every file is converted to one format and levelled to the same loudness.', 'Customer များ ဗီဒီယိုအောက်တွင် ထည့်နိုင်သော တေးဂီတ။ သုံးခွင့်ရှိသော တေးဂီတကိုသာ တင်ပါ (ဥပမာ royalty-free library)။ ဖိုင်တိုင်းကို format တစ်မျိုးတည်းနှင့် အသံကျယ်မှု တူညီအောင် ပြောင်းပါမည်။', 'เพลงที่ลูกค้าใส่ใต้วิดีโอได้ อัปโหลดเฉพาะเพลงที่มีสิทธิ์ใช้ (เช่นคลังเพลงปลอดค่าลิขสิทธิ์) ทุกไฟล์จะถูกแปลงเป็นรูปแบบเดียวและปรับความดังให้เท่ากัน'],
    add: ['Add music', 'တေးဂီတ ထည့်ရန်', 'เพิ่มเพลง'],
    file: ['Music file', 'တေးဂီတ ဖိုင်', 'ไฟล์เพลง'], choose: ['Choose file', 'ဖိုင် ရွေးရန်', 'เลือกไฟล์'],
    fileHint: ['MP3, M4A, WAV or OGG · 5 s to 15 min · up to 40 MB', 'MP3, M4A, WAV, OGG · ၅ စက္ကန့်မှ ၁၅ မိနစ် · 40 MB အထိ', 'MP3, M4A, WAV, OGG · 5 วิ ถึง 15 นาที · สูงสุด 40 MB'],
    name: ['Title', 'အမည်', 'ชื่อ'], mood: ['Mood', 'ခံစားချက်', 'อารมณ์'],
    upload: ['Upload', 'တင်ရန်', 'อัปโหลด'], uploading: ['Processing…', 'ပြင်ဆင်နေသည်…', 'กำลังประมวลผล…'],
    empty: ['No music yet. Add the first track.', 'တေးဂီတ မရှိသေးပါ။ ပထမဆုံး ထည့်ပါ။', 'ยังไม่มีเพลง เพิ่มเพลงแรก'],
    shown: ['Shown to customers', 'Customer များ မြင်ရသည်', 'แสดงให้ลูกค้า'], hidden: ['Hidden', 'ဖျောက်ထားသည်', 'ซ่อน'],
    show: ['Show', 'ပြရန်', 'แสดง'], hide: ['Hide', 'ဖျောက်ရန်', 'ซ่อน'], remove: ['Delete', 'ဖျက်ရန်', 'ลบ'],
    confirm: ['Delete this track? Videos already exported keep their music; new exports will not use it.', 'ဤတေးဂီတကို ဖျက်မလား။ ထုတ်ပြီးသား ဗီဒီယိုများတွင် ဆက်ရှိမည်၊ အသစ်ထုတ်မည့် ဗီဒီယိုများတွင် မပါတော့ပါ။', 'ลบเพลงนี้หรือไม่ วิดีโอที่ส่งออกแล้วยังมีเพลงอยู่ แต่การส่งออกใหม่จะไม่ใช้'],
    saved: ['Saved', 'သိမ်းပြီးပါပြီ', 'บันทึกแล้ว'], added: ['Music added', 'တေးဂီတ ထည့်ပြီးပါပြီ', 'เพิ่มเพลงแล้ว'], deleted: ['Deleted', 'ဖျက်ပြီးပါပြီ', 'ลบแล้ว'],
    failed: ['Something went wrong', 'အဆင်မပြေပါ', 'เกิดข้อผิดพลาด'],
    up: ['Move up', 'အပေါ်ရွှေ့ရန်', 'เลื่อนขึ้น'], down: ['Move down', 'အောက်ရွှေ့ရန်', 'เลื่อนลง'],
    plan: ['Customers on plans with “Background Music” switched on (Admin → Packages) can use these tracks.', 'Admin → Packages တွင် “Background Music” ဖွင့်ထားသော plan ရှိ customer များ သုံးနိုင်သည်။', 'ลูกค้าในแพ็กเกจที่เปิด “Background Music” (Admin → Packages) ใช้เพลงเหล่านี้ได้'],
} as const;
const moods: Record<string, [string, string, string]> = { calm: ['Calm', 'အေးဆေး', 'สงบ'], suspense: ['Suspense', 'ရင်ခုန်', 'ระทึก'], epic: ['Epic', 'ခမ်းနား', 'ยิ่งใหญ่'], sad: ['Sad', 'ဝမ်းနည်း', 'เศร้า'], happy: ['Happy', 'ပျော်ရွှင်', 'สนุก'], action: ['Action', 'အက်ရှင်', 'แอ็กชัน'], horror: ['Horror', 'ကြောက်စရာ', 'สยองขวัญ'], romantic: ['Romantic', 'အချစ်', 'โรแมนติก'] };

export default function AdminMusic({ tracks: initial, moods: moodKeys, endpoints }: Props) {
    const { locale } = usePage<SharedData>().props;
    const index = locale === 'my' ? 1 : locale === 'th' ? 2 : 0;
    const t = (key: keyof typeof text) => text[key][index];
    const toast = useToast();
    const [tracks, setTracks] = useState(initial);
    const [file, setFile] = useState<File | null>(null), [title, setTitle] = useState(''), [mood, setMood] = useState(moodKeys[0] ?? 'calm');
    const [busy, setBusy] = useState(false), [errors, setErrors] = useState<Record<string, string[]>>({}), [playing, setPlaying] = useState<number | null>(null);
    const input = useRef<HTMLInputElement>(null), audio = useRef<HTMLAudioElement | null>(null);
    const url = (id: number) => endpoints.track.replace('__ID__', String(id));
    const moodLabel = (key: string) => moods[key]?.[index] ?? key;
    function fail(e: unknown) { const fields = e instanceof MediaApiError ? e.fields : {}; setErrors(fields); toast.error(Object.values(fields).flat().join(' ') || t('failed')); }
    async function upload() {
        if (!file || !title.trim()) return;
        setBusy(true); setErrors({});
        const form = new FormData(); form.append('file', file); form.append('title', title.trim()); form.append('mood', mood);
        try { const data = await mediaApi<{ tracks: Track[] }>(endpoints.upload, 'POST', form); setTracks(data.tracks); setFile(null); setTitle(''); toast.success(t('added')); } catch (e) { fail(e); } finally { setBusy(false); }
    }
    async function update(track: Track, patch: Partial<Track>) {
        try { const data = await mediaApi<{ tracks: Track[] }>(url(track.id), 'PATCH', patch); setTracks(data.tracks); toast.success(t('saved')); } catch (e) { fail(e); }
    }
    async function remove(track: Track) {
        if (!window.confirm(t('confirm'))) return;
        try { const data = await mediaApi<{ tracks: Track[] }>(url(track.id), 'DELETE'); setTracks(data.tracks); toast.success(t('deleted')); } catch (e) { fail(e); }
    }
    async function move(position: number, step: -1 | 1) {
        const other = tracks[position + step]; const track = tracks[position];
        if (!other || !track) return;
        await update(track, { sort: other.sort }); await update(other, { sort: track.sort });
    }
    function listen(track: Track) {
        audio.current?.pause();
        if (playing === track.id) { setPlaying(null); return; }
        const player = new Audio(track.url); audio.current = player; setPlaying(track.id); player.onended = () => setPlaying(null); void player.play().catch(() => setPlaying(null));
    }
    return <AppLayout frame="preferences" area="admin" adminPage="music" breadcrumbLabel={t('title')}><Head title={t('title')} />
        <section className="bk-admin">
            <header className="bk-card-head"><StudioIcon name="headphones" /><div><strong className="bk-admin-title">{t('title')}</strong><small>{t('hint')}</small></div></header>
            <p className="bk-notice"><StudioIcon name="info" /><span>{t('plan')}</span></p>
            <section className="bk-card">
                <header className="bk-card-head"><StudioIcon name="upload" /><div><strong>{t('add')}</strong><small>{t('fileHint')}</small></div></header>
                <div className="bk-admin-form">
                    <div className="bk-field"><span>{t('file')}</span><input ref={input} type="file" hidden accept="audio/*,.mp3,.m4a,.wav,.ogg" onChange={e => { const next = e.target.files?.[0] ?? null; e.target.value = ''; setFile(next); if (next && !title) setTitle(next.name.replace(/\.[^.]+$/, '').slice(0, 80)); }} />
                        <button type="button" className="bk-pill" disabled={busy} onClick={() => input.current?.click()}><StudioIcon name="file" />{file ? file.name : t('choose')}</button>{errors.file && <small role="alert" className="bk-failed">{errors.file.join(' ')}</small>}</div>
                    <label className="bk-field"><span>{t('name')}</span><input value={title} maxLength={80} onChange={e => setTitle(e.target.value)} />{errors.title && <small role="alert" className="bk-failed">{errors.title.join(' ')}</small>}</label>
                    <div className="bk-field"><span>{t('mood')}</span><SelectField label={t('mood')} value={mood} onChange={setMood} options={moodKeys.map(key => ({ value: key, label: moodLabel(key) }))} /></div>
                    <button type="button" className="bk-pill is-primary" disabled={busy || !file || !title.trim()} onClick={() => void upload()}><StudioIcon name={busy ? 'loader' : 'upload'} className={busy ? 'is-spinning' : ''} />{busy ? t('uploading') : t('upload')}</button>
                </div>
            </section>
            {tracks.length === 0 ? <p className="bk-muted"><StudioIcon name="info" />{t('empty')}</p> : <div className="bk-track-list">{tracks.map((track, position) => <article key={track.id} className={'bk-track' + (track.active ? '' : ' is-hidden')}>
                <button type="button" className="bk-round" aria-label={playing === track.id ? 'Stop' : 'Play'} onClick={() => listen(track)}><StudioIcon name={playing === track.id ? 'stop' : 'play'} /></button>
                <div className="bk-track-body"><strong>{track.title}</strong><small>{moodLabel(track.mood)} · {formatTime(track.duration)} · {formatBytes(track.bytes)} · {track.active ? t('shown') : t('hidden')}</small></div>
                <div className="bk-row"><button type="button" className="bk-round" aria-label={t('up')} title={t('up')} disabled={position === 0} onClick={() => void move(position, -1)}><StudioIcon name="move-up" /></button><button type="button" className="bk-round" aria-label={t('down')} title={t('down')} disabled={position === tracks.length - 1} onClick={() => void move(position, 1)}><StudioIcon name="move-down" /></button>
                    <button type="button" className="bk-pill" onClick={() => void update(track, { active: !track.active })}><StudioIcon name={track.active ? 'eye-off' : 'eye'} />{track.active ? t('hide') : t('show')}</button>
                    <button type="button" className="bk-pill" onClick={() => void remove(track)}><StudioIcon name="trash" />{t('remove')}</button></div>
            </article>)}</div>}
        </section>
    </AppLayout>;
}
