import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import type { SharedData } from '@/types';

const words = {
    title: ['Media Library', 'မီဒီယာ စာကြည့်တိုက်', 'คลังสื่อ'],
    subtitle: ['Tabs, keywords, channels, Editor’s Picks and the YouTube key for the customer Media Library.', 'Customer Media Library ၏ Tab၊ keyword၊ channel၊ Editor’s Picks နှင့် YouTube key။', 'แท็บ คีย์เวิร์ด ช่อง รายการแนะนำ และคีย์ YouTube ของคลังสื่อ'],
    save: ['Save changes', 'ပြောင်းလဲမှု သိမ်းရန်', 'บันทึกการเปลี่ยนแปลง'], discard: ['Discard', 'ပယ်ဖျက်ရန်', 'ยกเลิก'], saved: ['Saved', 'သိမ်းပြီး', 'บันทึกแล้ว'],
    unsaved: ['Unsaved changes', 'မသိမ်းရသေးသော ပြောင်းလဲမှု', 'มีการเปลี่ยนแปลงที่ยังไม่บันทึก'], error: ['Something went wrong. Try again.', 'မအောင်မြင်ပါ။ ပြန်စမ်းပါ။', 'เกิดข้อผิดพลาด ลองอีกครั้ง'],
    apiTitle: ['YouTube Data API', 'YouTube Data API', 'YouTube Data API'], connected: ['Connected', 'ချိတ်ဆက်ပြီး', 'เชื่อมต่อแล้ว'], notSet: ['Not set', 'မထည့်ရသေး', 'ยังไม่ตั้งค่า'],
    apiHint: ['Google Cloud → APIs & Services → enable “YouTube Data API v3” → Credentials → API key. Restrict it to YouTube Data API v3. Free quota: 10,000 units a day.', 'Google Cloud → APIs & Services → “YouTube Data API v3” ဖွင့် → Credentials → API key။ YouTube Data API v3 သာ သုံးခွင့်ပေးပါ။ အခမဲ့ quota — တစ်ရက် 10,000 units။', 'Google Cloud → APIs & Services → เปิด “YouTube Data API v3” → Credentials → API key จำกัดให้ใช้เฉพาะ YouTube Data API v3 โควตาฟรี 10,000 หน่วย/วัน'],
    keyPlaceholder: ['Paste a new API key', 'API key အသစ် ထည့်ပါ', 'วางคีย์ API ใหม่'], saveKey: ['Save key', 'Key သိမ်းရန်', 'บันทึกคีย์'], clearKey: ['Remove', 'ဖယ်ရှားရန်', 'ลบ'],
    test: ['Test connection', 'ချိတ်ဆက်မှု စမ်းရန်', 'ทดสอบการเชื่อมต่อ'], testOk: ['YouTube answered — the key works.', 'YouTube တုံ့ပြန်ပါပြီ — key အလုပ်လုပ်သည်။', 'YouTube ตอบกลับแล้ว — คีย์ใช้งานได้'],
    testKey: ['The key was refused. Check it and its API restriction.', 'Key ကို ငြင်းပယ်သည်။ Key နှင့် API restriction ကို စစ်ပါ။', 'คีย์ถูกปฏิเสธ ตรวจสอบคีย์และข้อจำกัด API'], testLimit: ['Today’s quota is used up. It resets at midnight Pacific time.', 'ယနေ့ quota ကုန်ပြီ။ Pacific အချိန် သန်းခေါင်တွင် ပြန်စမည်။', 'โควตาวันนี้หมดแล้ว รีเซ็ตเที่ยงคืนเวลาแปซิฟิก'],
    testNetwork: ['YouTube could not be reached.', 'YouTube သို့ မရောက်နိုင်ပါ။', 'ติดต่อ YouTube ไม่ได้'], keyRemoved: ['Key removed', 'Key ဖယ်ရှားပြီး', 'ลบคีย์แล้ว'], keySaved: ['Key saved', 'Key သိမ်းပြီး', 'บันทึกคีย์แล้ว'],
    confirmClear: ['Remove the YouTube key? YouTube tabs will close for customers; Free Classics stay open.', 'YouTube key ကို ဖယ်မလား? Customer များအတွက် YouTube tab များ ပိတ်သွားမည်၊ Free Classics ဆက်ဖွင့်ထားမည်။', 'ลบคีย์ YouTube? แท็บ YouTube จะปิดสำหรับลูกค้า หนังคลาสสิกฟรียังเปิดอยู่'],
    quota: ['Quota today', 'ယနေ့ Quota', 'โควตาวันนี้'], units: ['{used} / {limit} units', '{used} / {limit} units', '{used} / {limit} หน่วย'], hitRate: ['Cache hit rate', 'Cache hit rate', 'อัตราแคช'],
    exhausted: ['Used up', 'ကုန်ပြီ', 'หมดแล้ว'],
    s_tabs: ['Tabs & Keywords', 'Tab နှင့် Keyword', 'แท็บและคีย์เวิร์ด'], s_channels: ['Channels', 'Channel များ', 'ช่อง'], s_picks: ["Editor's Picks", 'Editor ရွေးချယ်ချက်', 'รายการแนะนำ'], s_hidden: ['Hidden', 'ဖျောက်ထားသည်', 'ซ่อน'], s_usage: ['Usage', 'အသုံးပြုမှု', 'การใช้งาน'],
    tabsHint: ['Trending, Free Classics and Saved are always shown. Order, keywords and defaults below apply to every customer.', 'Trending၊ Free Classics နှင့် Saved ကို အမြဲပြသည်။ အောက်ပါ အစီအစဉ်၊ keyword နှင့် default များ customer အားလုံးအတွက် သက်ရောက်သည်။', 'มาแรง หนังคลาสสิกฟรี และที่บันทึกไว้จะแสดงเสมอ ลำดับ คีย์เวิร์ด และค่าเริ่มต้นด้านล่างใช้กับลูกค้าทุกคน'],
    tab_movies: ['Movies', 'ရုပ်ရှင်', 'ภาพยนตร์'], tab_series: ['Series & Drama', 'စီးရီး / ဒရာမာ', 'ซีรีส์และละคร'], tab_anime: ['Anime', 'Anime', 'อนิเมะ'], tab_football: ['Football', 'ဘောလုံး', 'ฟุตบอล'], tab_dhamma: ['Dhamma', 'ဓမ္မ', 'ธรรมะ'], tab_recaps: ['Best Recaps', 'Recap ကောင်းများ', 'สรุปยอดนิยม'],
    tab_trending: ['Trending', 'Trending', 'มาแรง'], tab_free: ['Free Classics', 'Free Classics', 'หนังคลาสสิกฟรี'],
    keywords: ['Keywords', 'Keyword များ', 'คีย์เวิร์ด'], addKeyword: ['Add keyword', 'Keyword ထည့်ရန်', 'เพิ่มคีย์เวิร์ด'], length: ['Length', 'အရှည်', 'ความยาว'], country: ['Country', 'နိုင်ငံ', 'ประเทศ'], on: ['On', 'ဖွင့်', 'เปิด'], off: ['Off', 'ပိတ်', 'ปิด'],
    up: ['Move up', 'အပေါ်ရွှေ့', 'เลื่อนขึ้น'], down: ['Move down', 'အောက်ရွှေ့', 'เลื่อนลง'], remove: ['Remove', 'ဖယ်ရန်', 'ลบ'],
    l_any: ['Any', 'အားလုံး', 'ทั้งหมด'], l_short: ['Short', 'တို', 'สั้น'], l_medium: ['Medium', 'အလယ်', 'กลาง'], l_long: ['Long', 'ရှည်', 'ยาว'], l_full: ['Full length', 'အပြည့်', 'เต็มเรื่อง'],
    c_world: ['Worldwide', 'ကမ္ဘာတစ်ဝှမ်း', 'ทั่วโลก'],
    channelsHint: ['Dhamma and Best Recaps show the newest uploads of these channels first (cheap on quota). Paste a channel link, @handle or ID.', 'Dhamma နှင့် Best Recaps တွင် ဤ channel များ၏ upload အသစ်ကို အရင်ပြသည် (quota သက်သာ)။ Channel link၊ @handle သို့မဟုတ် ID ထည့်ပါ။', 'ธรรมะและสรุปยอดนิยมจะแสดงวิดีโอใหม่ของช่องเหล่านี้ก่อน (ประหยัดโควตา) วางลิงก์ช่อง @handle หรือ ID'],
    channelPlaceholder: ['https://youtube.com/@channel or UC…', 'https://youtube.com/@channel သို့မဟုတ် UC…', 'https://youtube.com/@channel หรือ UC…'], find: ['Find', 'ရှာရန်', 'ค้นหา'], add: ['Add', 'ထည့်ရန်', 'เพิ่ม'],
    subs: ['{n} subscribers', 'Subscriber {n}', 'ผู้ติดตาม {n}'], showIn: ['Show in', 'ပြမည့်နေရာ', 'แสดงใน'], noChannels: ['No channels yet.', 'Channel မရှိသေးပါ။', 'ยังไม่มีช่อง'], already: ['Already added', 'ထည့်ပြီးသား', 'เพิ่มแล้ว'],
    picksHint: ['Pinned at the top of a tab for every customer. Paste a YouTube or archive.org link.', 'Customer အားလုံးအတွက် Tab ၏ ထိပ်တွင် ချိတ်ထားမည်။ YouTube သို့မဟုတ် archive.org link ထည့်ပါ။', 'ปักหมุดไว้บนสุดของแท็บสำหรับลูกค้าทุกคน วางลิงก์ YouTube หรือ archive.org'],
    videoPlaceholder: ['https://youtube.com/watch?v=… or archive.org/details/…', 'https://youtube.com/watch?v=… သို့မဟုတ် archive.org/details/…', 'https://youtube.com/watch?v=… หรือ archive.org/details/…'],
    label: ['Label', 'Label', 'ป้าย'], labelPlaceholder: ['e.g. Must watch', 'ဥပမာ Must watch', 'เช่น ต้องดู'], tab: ['Tab', 'Tab', 'แท็บ'], noPicks: ['No picks yet.', 'ရွေးချယ်ချက် မရှိသေးပါ။', 'ยังไม่มีรายการแนะนำ'],
    hiddenHint: ['Hidden videos and channels never appear for customers — in any tab or search.', 'ဖျောက်ထားသော ဗီဒီယိုနှင့် channel များ customer များထံ မည်သည့် Tab သို့မဟုတ် ရှာဖွေမှုတွင်မှ မပေါ်ပါ။', 'วิดีโอและช่องที่ซ่อนจะไม่แสดงต่อลูกค้าในทุกแท็บหรือการค้นหา'],
    hideVideo: ['Hide a video', 'ဗီဒီယို ဖျောက်ရန်', 'ซ่อนวิดีโอ'], hideChannel: ['Hide a channel', 'Channel ဖျောက်ရန်', 'ซ่อนช่อง'], reason: ['Reason (optional)', 'အကြောင်းပြချက် (မဖြစ်မနေ မဟုတ်)', 'เหตุผล (ไม่บังคับ)'],
    hide: ['Hide', 'ဖျောက်ရန်', 'ซ่อน'], unhide: ['Unhide', 'ပြန်ပြရန်', 'เลิกซ่อน'], noHidden: ['Nothing hidden.', 'ဖျောက်ထားသည် မရှိပါ။', 'ไม่มีรายการที่ซ่อน'], video: ['Video', 'ဗီဒီယို', 'วิดีโอ'], channel: ['Channel', 'Channel', 'ช่อง'],
    topSearches: ['Top searches this week', 'ဒီအပတ် အများဆုံး ရှာဖွေမှု', 'คำค้นยอดนิยมสัปดาห์นี้'], topSent: ['Most sent to Studio this week', 'ဒီအပတ် Studio သို့ အများဆုံး ပို့သည်', 'ส่งไป Studio มากที่สุดสัปดาห์นี้'],
    nothingYet: ['Nothing yet this week.', 'ဒီအပတ် မရှိသေးပါ။', 'ยังไม่มีในสัปดาห์นี้'], times: ['{n}×', '{n} ကြိမ်', '{n} ครั้ง'],
    s_downloads: ['YouTube downloads', 'YouTube download', 'ดาวน์โหลด YouTube'],
    downloadsHint: ['Protects the server from being blocked by YouTube when customers import links. A video imported recently is reused from the cache without downloading again, and it does not count toward plan limits. Set per-plan daily limits in Packages. 0 turns a guard off.', 'Customer များ YouTube link import လုပ်ရာတွင် YouTube က server ကို မပိတ်ဆို့စေရန် ကာကွယ်သည်။ မကြာမီက import ထားသော ဗီဒီယိုကို ထပ်မ download ဘဲ cache မှ ပြန်သုံးပြီး plan limit တွင် မရေတွက်ပါ။ Plan အလိုက် တစ်ရက် limit ကို Packages တွင် သတ်မှတ်ပါ။ 0 = မကန့်သတ်။', 'ป้องกันไม่ให้ YouTube บล็อกเซิร์ฟเวอร์เมื่อลูกค้านำเข้าลิงก์ วิดีโอที่นำเข้าเมื่อเร็ว ๆ นี้จะใช้ซ้ำจากแคชโดยไม่ดาวน์โหลดใหม่และไม่นับในขีดจำกัดแพ็กเกจ ตั้งขีดจำกัดต่อวันของแต่ละแพ็กเกจใน Packages 0 = ปิด'],
    dl_hourly_max: ['Downloads per hour (whole platform)', 'တစ်နာရီ download အများဆုံး (platform တစ်ခုလုံး)', 'ดาวน์โหลดต่อชั่วโมง (ทั้งแพลตฟอร์ม)'],
    dl_hourly_max_hint: ['New link imports wait once this many downloads started this hour.', 'ဤနာရီအတွင်း ဤအရေအတွက် ပြည့်လျှင် link import အသစ်ကို ခဏ ငြင်းပါမည်။', 'เมื่อครบจำนวนนี้ในชั่วโมงนี้ การนำเข้าลิงก์ใหม่จะต้องรอ'],
    dl_gap_seconds: ['Seconds between downloads', 'Download တစ်ခုနှင့်တစ်ခုကြား စက္ကန့်', 'วินาทีระหว่างการดาวน์โหลด'],
    dl_gap_seconds_hint: ['Downloads are spaced out so they do not look like a burst.', 'Download များကို ဆက်တိုက် မဖြစ်စေရန် ခြား၍ လုပ်ပါမည်။', 'เว้นระยะการดาวน์โหลดเพื่อไม่ให้ดูเป็นการโหลดถี่'],
    dl_pause_after: ['Pause after bot checks in a row', 'Bot စစ်ဆေးမှု ဆက်တိုက် အကြိမ်ရေ ပြည့်လျှင် ရပ်ရန်', 'หยุดหลังถูกตรวจบอทติดกัน'],
    dl_pause_after_hint: ['When YouTube asks to "confirm you\'re not a bot" this many times in a row, link imports pause.', 'YouTube က "bot မဟုတ်ကြောင်း အတည်ပြုပါ" ဟု ဆက်တိုက် ဤအကြိမ် ပြောလျှင် link import ကို ရပ်ပါမည်။', 'เมื่อ YouTube ขอให้ยืนยันว่าไม่ใช่บอทติดกันครบจำนวนนี้ การนำเข้าลิงก์จะหยุดชั่วคราว'],
    dl_pause_minutes: ['Pause length', 'ရပ်ထားမည့် ကြာချိန်', 'ระยะเวลาหยุด'],
    dl_pause_minutes_hint: ['Customers are asked to upload the file meanwhile; you are notified.', 'ရပ်ထားစဉ် customer များကို ဖိုင် upload လုပ်ရန် ပြောပြီး Admin ကို အကြောင်းကြားပါမည်။', 'ระหว่างนี้ลูกค้าจะได้รับคำแนะนำให้อัปโหลดไฟล์ และคุณจะได้รับแจ้งเตือน'],
    dl_cache_days: ['Keep imported videos for', 'Import ထားသော ဗီဒီယို သိမ်းထားမည့် ရက်', 'เก็บวิดีโอที่นำเข้าไว้'],
    dl_cache_days_hint: ['Each reuse keeps it longer. 7 days fits how fast recap topics change.', 'ပြန်သုံးတိုင်း ပိုကြာကြာ သိမ်းပါမည်။ Recap ခေါင်းစဉ် ပြောင်းနှုန်းနှင့် ၇ ရက် ကိုက်ညီသည်။', 'ทุกครั้งที่ใช้ซ้ำจะเก็บนานขึ้น 7 วันเหมาะกับความเร็วที่หัวข้อเปลี่ยน'],
    dl_cache_gb: ['Cache size on the server', 'Server ပေါ်ရှိ cache အရွယ်အစား', 'ขนาดแคชบนเซิร์ฟเวอร์'],
    dl_cache_gb_hint: ['When full, the least recently used videos are removed first.', 'ပြည့်လျှင် မသုံးတာကြာဆုံး ဗီဒီယိုကို အရင် ဖျက်ပါမည်။', 'เมื่อเต็ม วิดีโอที่ไม่ได้ใช้นานที่สุดจะถูกลบก่อน'],
    perHour: ['/ hour', '/ နာရီ', '/ ชั่วโมง'], seconds: ['sec', 'စက္ကန့်', 'วินาที'], inARow: ['in a row', 'ဆက်တိုက်', 'ติดกัน'], minutes: ['min', 'မိနစ်', 'นาที'], days: ['days', 'ရက်', 'วัน'],
    dlRunning: ['Link imports are running', 'Link import လုပ်ဆောင်နေသည်', 'การนำเข้าลิงก์ทำงานอยู่'],
    dlThisHour: ['{n} downloads this hour', 'ဤနာရီ download {n} ခု', 'ดาวน์โหลด {n} รายการในชั่วโมงนี้'],
    dlPaused: ['Link imports are paused', 'Link import ကို ခဏ ရပ်ထားသည်', 'การนำเข้าลิงก์หยุดชั่วคราว'],
    dlPausedUntil: ['YouTube asked the server to prove it is not a bot. Imports resume at {time}.', 'YouTube က server ကို bot မဟုတ်ကြောင်း အတည်ပြုခိုင်းသည်။ {time} တွင် ပြန်စပါမည်။', 'YouTube ขอให้เซิร์ฟเวอร์ยืนยันว่าไม่ใช่บอท จะเริ่มใหม่เวลา {time}'],
    resumeNow: ['Resume now', 'ယခု ပြန်စရန်', 'เริ่มใหม่ตอนนี้'], resumed: ['Link imports resumed', 'Link import ပြန်စပါပြီ', 'เริ่มการนำเข้าลิงก์อีกครั้ง'],
    dlCache: ['{n} videos kept', 'ဗီဒီယို {n} ခု သိမ်းထားသည်', 'เก็บวิดีโอ {n} รายการ'],
    dlSaved: ['{n} downloads saved', 'Download {n} ကြိမ် ချွေတာပြီး', 'ประหยัดการดาวน์โหลด {n} ครั้ง'],
    quotaHint: ['A search costs 100 units; trending, channel lists and video details cost 1. Results are cached for 6–24 hours and pre-loaded nightly.', 'ရှာဖွေမှု တစ်ခု 100 units၊ trending၊ channel list နှင့် ဗီဒီယို အသေးစိတ် 1 unit။ ရလဒ်ကို ၆–၂၄ နာရီ cache ထားပြီး ညတိုင်း ကြိုဖွင့်ထားသည်။', 'การค้นหาใช้ 100 หน่วย มาแรง รายการช่อง และรายละเอียดวิดีโอใช้ 1 หน่วย ผลลัพธ์แคช 6–24 ชั่วโมงและโหลดล่วงหน้าทุกคืน'],
    conflict: ['Someone else changed these settings. Reload and try again.', 'တစ်စုံတစ်ယောက်က ဤ settings ကို ပြောင်းထားသည်။ Reload လုပ်ပြီး ပြန်စမ်းပါ။', 'มีผู้อื่นเปลี่ยนการตั้งค่านี้ โหลดใหม่แล้วลองอีกครั้ง'],
} as const;

export function useLibraryAdminText() {
    const { locale } = usePage<SharedData>().props;
    const index = locale === 'my' ? 1 : locale === 'th' ? 2 : 0;
    const t = useCallback((key: string, vars: Record<string, string | number> = {}) => {
        const entry = (words as Record<string, readonly string[]>)[key];
        let text = entry ? entry[index] : key;
        for (const [name, value] of Object.entries(vars)) text = text.replaceAll('{' + name + '}', String(value));
        return text;
    }, [index]);
    return { t, lang: locale === 'my' ? 'my-MM' : locale === 'th' ? 'th-TH' : 'en-US' };
}
