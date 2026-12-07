import { usePage } from '@inertiajs/react';
import type { SharedData } from '@/types';

const words = {
    shortsMaker: ['Shorts Maker', 'Shorts Maker', 'Shorts Maker'],
    shortsHint: ['AI finds the best moments and makes vertical 9:16 shorts with animated captions.', 'AI က အကောင်းဆုံး အပိုင်းများကို ရှာပြီး animated caption ပါသော 9:16 ဒေါင်လိုက် short များ ထုတ်ပေးသည်။', 'AI หาช่วงที่ดีที่สุดและสร้างคลิปแนวตั้ง 9:16 พร้อมคำบรรยายเคลื่อนไหว'],
    count: ['Number of shorts', 'Short အရေအတွက်', 'จำนวนคลิป'],
    length: ['Clip length', 'Clip ကြာချိန်', 'ความยาวคลิป'],
    len_short: ['15–30 s', '၁၅–၃၀ စက္ကန့်', '15–30 วิ'], len_medium: ['30–60 s', '၃၀–၆၀ စက္ကန့်', '30–60 วิ'], len_long: ['60–90 s', '၆၀–၉၀ စက္ကန့်', '60–90 วิ'],
    lenShortHint: ['Fast hooks', 'အမြန် hook', 'ฮุกเร็ว'], lenMediumHint: ['Best for most', 'အများစုအတွက် အကောင်းဆုံး', 'เหมาะกับส่วนใหญ่'], lenLongHint: ['Full stories', 'ဇာတ်လမ်းအပြည့်', 'เล่าเรื่องเต็ม'],
    captionStyle: ['Caption style', 'Caption ပုံစံ', 'สไตล์คำบรรยาย'],
    style_pop: ['Bold Pop', 'Bold Pop', 'Bold Pop'], style_karaoke: ['Karaoke', 'Karaoke', 'คาราโอเกะ'], style_bounce: ['Bounce', 'Bounce', 'เด้ง'], style_neon: ['Neon Glow', 'Neon Glow', 'นีออน'],
    style_marker: ['Marker', 'Marker', 'มาร์กเกอร์'], style_typewriter: ['Typewriter', 'Typewriter', 'พิมพ์ดีด'], style_comic: ['Comic', 'Comic', 'การ์ตูน'], style_minimal: ['Clean', 'Clean', 'เรียบง่าย'],
    highlight: ['Highlight color', 'အသားပေး အရောင်', 'สีไฮไลต์'], custom: ['Custom', 'ကိုယ်တိုင်ရွေး', 'กำหนดเอง'],
    captionLang: ['Caption language', 'Caption ဘာသာ', 'ภาษาคำบรรยาย'], original: ['Original (as spoken)', 'မူရင်း (ပြောသည့်အတိုင်း)', 'ต้นฉบับ (ตามที่พูด)'],
    titleOn: ['Title on top', 'အပေါ်တွင် ခေါင်းစဉ်', 'ชื่อด้านบน'], titleOnHint: ['A catchy hook in a box for the whole clip', 'Clip တစ်ခုလုံး ပေါ်နေမည့် စိတ်ဝင်စားစရာ ခေါင်းစဉ်', 'ฮุกเด่นในกรอบตลอดคลิป'],
    wordsOn: ['Spoken captions', 'ပြောသံ caption', 'คำบรรยายเสียงพูด'], wordsOnHint: ['Word-by-word animated captions', 'စကားလုံးလိုက် animated caption', 'คำบรรยายเคลื่อนไหวทีละคำ'],
    upper: ['UPPERCASE', 'စာလုံးကြီး (English)', 'ตัวพิมพ์ใหญ่'], position: ['Caption position', 'Caption နေရာ', 'ตำแหน่งคำบรรยาย'],
    pos_upper: ['Upper', 'အပေါ်', 'บน'], pos_middle: ['Middle', 'အလယ်', 'กลาง'], pos_lower: ['Lower', 'အောက်', 'ล่าง'], size: ['Caption size', 'Caption အရွယ်', 'ขนาดคำบรรยาย'],
    framing: ['Vertical framing', 'ဒေါင်လိုက် ဘောင်ကွက်', 'การจัดเฟรมแนวตั้ง'],
    frame_smart: ['Smart crop (AI)', 'Smart crop (AI)', 'ครอปอัจฉริยะ (AI)'], frame_smartHint: ['Keeps the speaker in the 9:16 frame', 'ပြောနေသူကို 9:16 ဘောင်ထဲ ထားပေးသည်', 'ให้ผู้พูดอยู่ในเฟรม 9:16'],
    frame_center: ['Center crop', 'အလယ်မှ ဖြတ်', 'ครอปกึ่งกลาง'], frame_centerHint: ['Crops the middle of the video', 'ဗီဒီယို၏ အလယ်ကို ဖြတ်ယူသည်', 'ครอปส่วนกลางของวิดีโอ'],
    frame_blur: ['Blur background', 'နောက်ခံ blur', 'พื้นหลังเบลอ'], frame_blurHint: ['Whole video with a blurred backdrop', 'ဗီဒီယို အပြည့် + blur နောက်ခံ', 'วิดีโอเต็มพร้อมพื้นหลังเบลอ'],
    instructionsHint: ['Optional: tell the AI what to look for, e.g. “funny moments” or “football goals”.', 'ရွေးချယ်ရန်: AI ကို ဘာရှာရမလဲ ပြောပါ — ဥပမာ “ရယ်စရာ အပိုင်းများ”၊ “ဂိုးသွင်းချိန်များ”။', 'ไม่บังคับ: บอก AI ว่าจะหาอะไร เช่น “ช่วงตลก”'],
    brandMusic: ['Logo & music', 'Logo နှင့် နောက်ခံ သီချင်း', 'โลโก้และเพลง'],
    brandMusicHint: ['Added to every short when it is exported. You can leave these off.', 'Export လုပ်သည့်အခါ short တိုင်းတွင် ထည့်ပေးမည်။ မထည့်ဘဲ ထားလည်း ရသည်။', 'ใส่ในทุกคลิปตอนส่งออก จะไม่ใส่ก็ได้'],
    optional: ['Optional', 'မထည့်လည်း ရ', 'ไม่บังคับ'],
    confirmRefind: ['You changed settings that decide which moments are picked (caption language, number of shorts, clip length, framing or instructions). Find the best moments again? The current clips will be replaced.', 'Clip ရွေးပုံကို ပြောင်းစေမည့် setting (Caption ဘာသာ၊ Short အရေအတွက်၊ Clip ကြာချိန်၊ ဘောင်ကွက် သို့မဟုတ် ညွှန်ကြားချက်) ကို ပြောင်းထားသည်။ အကောင်းဆုံး အပိုင်းများကို အသစ် ပြန်ရှာမလား? လက်ရှိ clip များ အစားထိုးခံရမည်။', 'คุณเปลี่ยนการตั้งค่าที่ใช้เลือกช่วง (ภาษาคำบรรยาย จำนวนคลิป ความยาว การจัดเฟรม หรือคำสั่ง) ต้องการหาช่วงที่ดีที่สุดใหม่หรือไม่? คลิปปัจจุบันจะถูกแทนที่'],
    findMoments: ['Find the best moments', 'အကောင်းဆုံး အပိုင်းများ ရှာရန်', 'หาช่วงที่ดีที่สุด'],
    pickClips: ['Pick Clips', 'Clip ရွေးရန်', 'เลือกคลิป'], exportDownload: ['Export & Download', 'ထုတ်ပြီး Download', 'ส่งออกและดาวน์โหลด'],
    exportShorts: ['Export Shorts', 'Shorts ထုတ်ရန်', 'ส่งออกคลิป'], exportAgain: ['Export Again', 'ပြန်ထုတ်ရန်', 'ส่งออกอีกครั้ง'], editClips: ['Edit Clips', 'Clip ပြင်ရန်', 'แก้ไขคลิป'],
    selected: ['{count} of {total} clips selected', 'Clip {total} ခုအနက် {count} ခု ရွေးထားသည်', 'เลือก {count} จาก {total} คลิป'],
    score: ['Viral score', 'Viral score', 'คะแนนไวรัล'], title: ['Title', 'ခေါင်းစဉ်', 'ชื่อ'], start: ['Start', 'စ', 'เริ่ม'], end: ['End', 'ဆုံး', 'จบ'], duration: ['Length', 'ကြာချိန်', 'ความยาว'],
    include: ['Include', 'ထည့်မည်', 'รวม'], captions: ['Captions', 'Caption များ', 'คำบรรยาย'], editCaptions: ['Edit captions', 'Caption ပြင်ရန်', 'แก้ไขคำบรรยาย'], why: ['Why it works', 'ဘာကြောင့် ကောင်းလဲ', 'ทำไมถึงดี'],
    play: ['Play clip', 'Clip ဖွင့်ရန်', 'เล่นคลิป'], pause: ['Pause', 'ရပ်ရန်', 'หยุด'], nudgeBack: ['−0.5 s', '−0.5 s', '−0.5 วิ'], nudgeFwd: ['+0.5 s', '+0.5 s', '+0.5 วิ'],
    keyword: ['Key word', 'အသားပေး စကားလုံး', 'คำสำคัญ'],
    previewNote: ['Live preview — the export uses the same style, timing and framing.', 'Live preview — ထုတ်မည့်ဗီဒီယိုတွင် ဤ style၊ အချိန်နှင့် ဘောင်ကွက်အတိုင်း ပါမည်။', 'ตัวอย่างสด — ไฟล์ส่งออกใช้สไตล์ เวลา และเฟรมเดียวกัน'],
    readyTitle: ['{count} shorts ready', 'Short {count} ခု အသင့်ဖြစ်ပါပြီ', 'คลิปพร้อม {count} คลิป'], readyHint: ['Download each one, or all of them at once.', 'တစ်ခုချင်း သို့မဟုတ် အားလုံး တစ်ခါတည်း download လုပ်နိုင်သည်။', 'ดาวน์โหลดทีละคลิปหรือทั้งหมดพร้อมกัน'],
    download: ['Download', 'Download', 'ดาวน์โหลด'], downloadAll: ['Download all', 'အားလုံး Download', 'ดาวน์โหลดทั้งหมด'],
    exporting: ['Making your shorts', 'Shorts များ ထုတ်နေသည်', 'กำลังสร้างคลิป'], analyzing: ['Finding the best moments', 'အကောင်းဆုံး အပိုင်းများ ရှာနေသည်', 'กำลังหาช่วงที่ดีที่สุด'],
    noClips: ['No clips yet. Choose your source and find the best moments first.', 'Clip မရှိသေးပါ။ Source ရွေးပြီး အကောင်းဆုံး အပိုင်းများ အရင်ရှာပါ။', 'ยังไม่มีคลิป เลือกแหล่งวิดีโอแล้วหาช่วงที่ดีที่สุดก่อน'],
    scoreHint: ['Viral score (1–100): how likely this clip is to stop people scrolling — the AI rates the hook in the first seconds and whether it is surprising, funny or emotional. Clips are sorted from the highest score.', 'Viral score (၁–၁၀၀): ဒီ clip က လူတွေ scroll ရပ်ပြီး ဆက်ကြည့်ချင်အောင် ဘယ်လောက် ဆွဲဆောင်နိုင်မလဲ — ပထမ စက္ကန့်ပိုင်း hook၊ ထူးဆန်း / ရယ်စရာ / စိတ်လှုပ်ရှားစရာ ပါမပါကို AI က အမှတ်ပေးထားသည်။ အမှတ်အမြင့်ဆုံးမှ စီထားသည်။', 'คะแนนไวรัล (1–100): โอกาสที่คลิปจะทำให้คนหยุดเลื่อน AI ให้คะแนนจากฮุกช่วงแรกและความน่าประหลาดใจ ตลก หรือซึ้ง เรียงจากคะแนนสูงสุด'],
    pickHint: ['Every ticked clip becomes its own short. Untick the ones you do not want, then export.', 'အမှန်ခြစ်ထားသော clip တိုင်းသည် Short တစ်ခုစီ ဖြစ်မည်။ မလိုသည်ကို ဖြုတ်ပြီး ထုတ်ပါ။', 'คลิปที่ติ๊กไว้จะกลายเป็นคลิปสั้นแยกกัน เอาติ๊กออกจากที่ไม่ต้องการ แล้วส่งออก'],
    readyOne: ['1 short ready', 'Short ၁ ခု အသင့်ဖြစ်ပါပြီ', 'คลิปพร้อม 1 คลิป'],
    cover: ['Hide original subtitles', 'မူရင်းစာတန်း ဖျောက်ရန်', 'ซ่อนคำบรรยายเดิม'], coverHint: ['Cuts off the bottom strip so burned-in text never shows', 'အောက်ခြေ စာတန်းအပိုင်းကို ဖြတ်ထုတ်၍ လုံးဝ မပြတော့ပါ', 'ตัดแถบด้านล่างออก ข้อความเดิมจะไม่แสดงเลย'],
    sampleTitle: ['Wonders that challenge our minds', 'ကမ္ဘာကြီးရဲ့ အံ့ဩစရာများ', 'สิ่งมหัศจรรย์ที่ท้าทายความคิด'],
    sampleWords: ['Wonders that challenge our mind', 'ဒီ သတ္တဝါ က အရမ်း ထူးဆန်း တယ်', 'สิ่ง มหัศจรรย์ ที่ ท้าทาย เรา'],
} as const;

export type ShortsWord = keyof typeof words;

export function useShortsText() {
    const { locale } = usePage<SharedData>().props;
    const index = locale === 'my' ? 1 : locale === 'th' ? 2 : 0;
    return (key: ShortsWord | string, vars: Record<string, string | number> = {}) => {
        const entry = (words as Record<string, readonly string[]>)[key];
        let text = entry ? entry[index] : key;
        for (const [name, value] of Object.entries(vars)) text = text.replaceAll('{' + name + '}', String(value));
        return text;
    };
}
