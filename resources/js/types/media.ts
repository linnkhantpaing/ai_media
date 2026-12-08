export interface NameDictionaryEntry { original: string; translated: string; pronunciation?: string; type?: 'character'|'place'|'term'|'other'; language?: string; note?: string }
export interface MediaSettings {
    fit_script_to_speed?:boolean; workflow?:'movie'|'translate'|'subtitles'|'shorts'; narration_lang?:string; subtitle_lang?:string; target_seconds?:number;
    narration_style?:string; story_order?:string; spoilers?:string; custom_style?:string; character_focus?:string; instructions?:string;
    name_dictionary?:NameDictionaryEntry[]; voice_delivery?:string; voice_pitch?:number; voice_polish?:'natural'|'broadcast'|'warm'; voice_engine?:number;
    subtitle_font?:string; subtitle_size?:number; subtitle_bold?:boolean; subtitle_outline?:number; subtitle_shadow?:number;
    subtitle_background?:boolean; subtitle_position?:string; subtitle_opacity?:number; quality?:string;
    mode: 'subs' | 'dub'; source_lang: string; output: 'burn' | 'srt' | 'mp3' | 'wav'; burn_subtitles: boolean; audio_track: 'mix' | 'narration'; duck_background: boolean; review_before_render: boolean;
    aspect: 'original' | '9:16' | '16:9' | '1:1'; fill: 'auto' | 'blur' | 'crop' | 'pad';
    voice: string; voice_style: string; speech_rate: number; voice_volume: number;
    keep_background: boolean; background_source?: 'clean' | 'fast'; background_volume: number; cover_mode: 'off' | 'manual';
    cover_style: 'smart_blur' | 'dark_box' | 'blur_strip'; cover_top: number; cover_height: number;
    subtitle_color: string; subtitle_lift: number; max_video_speed: number;
    shorts_count?:number; shorts_length?:'short'|'medium'|'long'; shorts_framing?:'smart'|'center'|'blur'; caption_style?:CaptionStyle; caption_lang?:string;
    caption_title?:boolean; caption_words?:boolean; caption_position?:'upper'|'middle'|'lower'; caption_color?:string; caption_size?:number; caption_case?:'upper'|'normal'; shorts_cover?:boolean;
    brand_mark?:'off'|'corner'|'center'|'moving'; brand_corner?:'tl'|'tr'|'bl'|'br'; brand_size?:'s'|'m'|'l'; brand_opacity?:number; brand_outro?:boolean; brand_outro_design?:OutroDesign;
    music_track?:string; music_volume?:number; music_duck?:boolean;
}
export type CaptionStyle='pop'|'karaoke'|'bounce'|'neon'|'marker'|'typewriter'|'comic'|'minimal';
export interface ShortBeat { start:number; end:number; text:string; highlight?:string }
export interface ShortClip extends MediaLine { title?:string; hook?:string; hooks?:Partial<Record<'en'|'my'|'th',string>>; score?:number; focus_x?:number; beats?:ShortBeat[] }
export interface ShortExport { index:number; title:string; start:number; end:number; duration:number; bytes:number; width:number; height:number; video:string; poster:string; download:string }
export interface MediaLine { scene_id?: string; audio_muted?:boolean; subtitle_hidden?:boolean; index: number; start: number; end: number; source_text: string; text: string; subtitle_text?:string; planned_duration?:number; included?:boolean; locked?:boolean; note?:string; voice_take?:number }
export interface MediaProject {
    narrationFitReady?:boolean; scriptRevision?:string; id: string; title: string; filename: string; bytes: number; uploadedBytes: number;
    sourceProgress?:number; status: string; errorCode: string | null; storageDisk: string; fingerprint: string | null;
    allowance?: {estimated_seconds:number;videos:number;available_seconds:number;workflow?:string}|null;
    sourceType: 'upload' | 'youtube'; sourceUrl: string | null;
    import: { stage: string; downloadedBytes: number; cancelRequested: boolean } | null;
    metadata: { duration: number; width: number; height: number; aspect: string; audio: boolean; poster: boolean; output?: { format?: string; duration?: number; bytes: number; width?: number; height?: number; segments: number } } | null;
    settings: MediaSettings; lines: MediaLine[]; shorts?: ShortExport[]; postKit?: PostKit | null; updatedAt: string; hasOutput: boolean; hasAudio: boolean; hasSubtitles: boolean; previewBusy: boolean; latestPreview: MediaPreview | null;
    run: { id: string; status: string; phase: string; stage: string; progress: number; stageProgress?:number; stages: Record<string, string>; errorCode: string | null; cancelRequested: boolean; retryAt?: string | null; queue?: { position: number; minutes: number } | null } | null;
    links: Record<'scenes' | 'retake' | 'styledSubtitles' | 'status' | 'upload' | 'complete' | 'update' | 'destroy' | 'uploadPage' | 'setup' | 'analysis' | 'start' | 'generate' | 'script' | 'retry' | 'cancel' | 'reopen' | 'importRetry' | 'importCancel' | 'source' | 'poster' | 'video' | 'audio' | 'previews' | 'subtitles' | 'shorts', string>;
}
export interface MediaPageProps {
    testingMode?:boolean; features?:Record<string,boolean>|null; workflows?:Record<'movie'|'translate'|'subtitles'|'shorts',StudioWorkflowRule>|null; watermark?:boolean; maxResolution?:number|null; brandKit?:BrandKit; brandKitUrl?:string; musicTracks?:MusicTrack[]; planActive?:boolean; billingUrl?:string; personalDefaults?:Partial<MediaSettings>; startPreset?:{id:number;name:string}|null; studioDefaults?:MediaSettings; initialProject: MediaProject | null; recentProjects?: MediaProject[];
    runtime: { mediaReady: boolean; aiReady: boolean; backgroundSeparation: boolean; fastBackground?: boolean; voices: string[]; youtubeReady: boolean; youtubeImport?: boolean };
    limits: { bytes: number; duration: number; chunkBytes: number };
    storage: { disk: string; ready: boolean; used: number; limit: number };
    dictionaryUrl: string; presetsUrl: string; youtubeImportUrl: string; initializeUrl: string; resumeUrlTemplate: string;
}
export interface LibraryFilters {
    status: string; q: string; mode: string; source: string; date: string; from: string; to: string; sort: string; view: string;
}
export type LibraryProject = Omit<MediaProject, 'lines' | 'fingerprint' | 'sourceUrl'> & {
    hasScript: boolean; createdAt: string; outputState: 'none' | 'current' | 'previous' | 'unknown'; changesPending: boolean; publishedAt: string | null;
};
export interface LibraryPageProps {
    frame: import('@/types').FrameKey;
    projects: { data: LibraryProject[]; current_page: number; last_page: number; total: number; from: number | null; to: number | null };
    filters: LibraryFilters; counts: Record<string, number>; libraryTimezone: string;
    storage: MediaPageProps['storage'];
}
export interface MediaPreset {id:number;name:string;settings:MediaSettings}
export interface TimingLine {index:number;original:number;voice:number;output:number;extra:number;textHash:string}
export interface MediaPreview {id:string;kind:'voice'|'video'|'timing'|'shorten'|'rewrite'|'fit';status:'queued'|'running'|'completed'|'failed'|'cancelled';progress:number;errorCode:string|null;cancelRequested:boolean;matchesCurrent:boolean;result:{retryAt?:string;work?:{phase:string;scene?:number;total:number;completed:number;attempt?:number};ready?:boolean;signature?:string;scenes?:MediaLine[];measurements?:{index:number;target:number;actual:number;ready:boolean;locked?:boolean;muted?:boolean}[];rate?:number;target?:number;sceneId?:string|null;duration?:number;line?:number;text?:string;originalHash?:string;lines?:TimingLine[];warningCount?:number}|null;links:{status:string;cancel:string;file:string|null}}

export type StudioWorkflowRule={access:'included'|'locked'|'hidden';minutes:number|null;max_video_seconds:number|null;max_target_seconds:number|null;credits:number;total:number|null;used:number;reserved:number;available:number|null};

export type OutroButton = 'like'|'follow'|'subscribe'|'share';
export type OutroDesign = {template:string; headline:string; subline:string; buttons:OutroButton[]; background:string; accent:string; text:string; duration:number; sound:string; animation:string};
export type OutroTemplate = {id:string; category:'end'|'social'|'teaser'; headline:string; subline:string; defaults:OutroDesign; sample:string; poster:string};
export type BrandKitDefaults = {mark:'off'|'corner'|'center'|'moving'; corner:'tl'|'tr'|'bl'|'br'; size:'s'|'m'|'l'; opacity:number; outro:boolean; outro_design:OutroDesign};
export type BrandKit = {logo:{url:string;width:number;height:number}|null; handle:string; like_label:string; follow_label:string; placeholders:Record<OutroButton,string>; backgrounds:{id:string;url:string;width:number;height:number}[]; locale:string; templates:OutroTemplate[]; defaults:BrandKitDefaults};
export type MusicTrack = {id:string; title:string; mood:string; duration:number; url:string};
export type PostKitResult = {facebook:string; tiktok?:string; youtube_title?:string; youtube_description?:string; youtube_tags?:string[]; clips?:{clip:number;title:string;caption:string}[]};
export type PostKit = {status:'queued'|'running'|'ready'|'failed'; language:string; result:PostKitResult|null; errorCode:string|null; regenerationsLeft:number; generatedAt:string|null; links:{status:string;regenerate:string}};
