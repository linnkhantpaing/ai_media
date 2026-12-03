import { usePage } from '@inertiajs/react';
import type { SharedData } from '@/types';

/** Brand Kit, background music, post captions and thumbnail maker. [English, Burmese, Thai] */
const words = {
    // Studio Brand tab
    brand: ['Brand', 'Brand', 'แบรนด์'],
    brandTitle: ['Your logo on this video', 'ဤဗီဒီယိုတွင် သင့် logo', 'โลโก้ของคุณบนวิดีโอนี้'],
    brandHint: ['Protects your video from being re-uploaded as someone else’s. Set your logo once in Brand Kit.', 'သင့်ဗီဒီယိုကို အခြားသူက ကိုယ့်ဟာလို ပြန်တင်ခြင်းမှ ကာကွယ်သည်။ Logo ကို Brand Kit တွင် တစ်ကြိမ်သာ သတ်မှတ်ပါ။', 'ป้องกันไม่ให้ผู้อื่นนำวิดีโอไปอัปโหลดเป็นของตัวเอง ตั้งโลโก้ครั้งเดียวใน Brand Kit'],
    noBrand: ['Add your logo or channel name in Brand Kit first.', 'Brand Kit တွင် သင့် logo သို့မဟုတ် channel အမည်ကို အရင် ထည့်ပါ။', 'เพิ่มโลโก้หรือชื่อช่องใน Brand Kit ก่อน'],
    openBrandKit: ['Open Brand Kit', 'Brand Kit ဖွင့်ရန်', 'เปิด Brand Kit'],
    usingText: ['No logo yet — your channel name is used.', 'Logo မရှိသေး၍ channel အမည်ကို သုံးပါမည်။', 'ยังไม่มีโลโก้ — ใช้ชื่อช่องแทน'],
    placement: ['Placement', 'နေရာ', 'ตำแหน่ง'],
    mark_off: ['Off', 'မထည့်ပါ', 'ปิด'],
    mark_corner: ['Corner', 'ထောင့်', 'มุม'],
    mark_center: ['Big & faint', 'အလယ် ကြီးကြီး ဖျော့ဖျော့', 'ใหญ่และจาง'],
    mark_moving: ['Moving', 'ရွေ့နေမည်', 'เคลื่อนที่'],
    markHint_corner: ['Small and clean. Easy to see, but a crop can cut it off.', 'သေးသေး ရှင်းရှင်း။ မြင်ရလွယ်သော်လည်း crop ဖြတ်လျှင် ပျောက်နိုင်သည်။', 'เล็กและสะอาด เห็นง่าย แต่ถูกครอปออกได้'],
    markHint_center: ['Large and see-through in the middle. Very hard to remove.', 'အလယ်တွင် ကြီးကြီး အကြည်။ ဖျက်ရန် အလွန်ခက်သည်။', 'ใหญ่และโปร่งใสกลางจอ ลบออกยากมาก'],
    markHint_moving: ['Hops to another corner every 9 seconds. One crop can never remove it.', '၉ စက္ကန့်တိုင်း ထောင့်တစ်ခုမှ တစ်ခုသို့ ပြောင်းသည်။ Crop တစ်ခါတည်းဖြင့် ဖျက်၍ မရပါ။', 'ย้ายมุมทุก 9 วินาที ครอปครั้งเดียวลบไม่ได้'],
    corner: ['Corner', 'ထောင့်', 'มุม'],
    corner_tl: ['Top left', 'အပေါ် ဘယ်', 'บนซ้าย'], corner_tr: ['Top right', 'အပေါ် ညာ', 'บนขวา'],
    corner_bl: ['Bottom left', 'အောက် ဘယ်', 'ล่างซ้าย'], corner_br: ['Bottom right', 'အောက် ညာ', 'ล่างขวา'],
    startCorner: ['Starts at', 'စတင်မည့် ထောင့်', 'เริ่มที่'],
    size: ['Size', 'အရွယ်အစား', 'ขนาด'],
    size_s: ['Small', 'သေး', 'เล็ก'], size_m: ['Medium', 'အလယ်', 'กลาง'], size_l: ['Large', 'ကြီး', 'ใหญ่'],
    opacity: ['Visibility', 'မြင်သာမှု', 'ความชัด'],
    outro: ['Outro card (3 s)', 'အဆုံးသတ် card (၃ စက္ကန့်)', 'การ์ดปิดท้าย (3 วิ)'],
    outroHint: ['Ends the video with your logo, channel name and a follow line.', 'ဗီဒီယို အဆုံးတွင် logo၊ channel အမည်နှင့် Follow စာကြောင်း ပြပါမည်။', 'ปิดท้ายด้วยโลโก้ ชื่อช่อง และข้อความชวนติดตาม'],
    mp4Only: ['Added to MP4 videos only.', 'MP4 ဗီဒီယိုတွင်သာ ထည့်ပါမည်။', 'ใส่เฉพาะวิดีโอ MP4'],
    paidOnly: ['Your own logo is part of paid plans.', 'ကိုယ်ပိုင် logo ထည့်ခြင်းသည် Paid plan တွင် ပါဝင်သည်။', 'โลโก้ของคุณเองมีในแพ็กเกจแบบชำระเงิน'],
    viewPlans: ['View plans', 'Plan များ ကြည့်ရန်', 'ดูแพ็กเกจ'],
    noCopyNote: ['No watermark can stop every copy, but these make copying much harder.', 'Watermark မည်သည့်ပုံစံမဆို copy ကို ၁၀၀% မတားနိုင်သော်လည်း ကူးယူရန် အလွန်ခက်စေသည်။', 'ไม่มีลายน้ำแบบไหนกันการคัดลอกได้ 100% แต่ทำให้คัดลอกยากขึ้นมาก'],
    // Music
    music: ['Background music', 'နောက်ခံ တေးဂီတ', 'เพลงประกอบ'],
    musicHint: ['Copyright-safe music under your video. It gets quieter while anyone speaks.', 'Copyright ကင်းသော တေးဂီတကို ဗီဒီယိုအောက်တွင် ထည့်ပါမည်။ စကားပြောနေချိန် အသံ အလိုအလျောက် တိုးသွားမည်။', 'เพลงปลอดลิขสิทธิ์ใต้วิดีโอ เสียงจะเบาลงเองขณะมีคนพูด'],
    noMusic: ['No music', 'တေးဂီတ မထည့်ပါ', 'ไม่ใส่เพลง'],
    musicEmpty: ['No music has been added yet.', 'တေးဂီတ မထည့်ရသေးပါ။', 'ยังไม่มีเพลง'],
    musicVolume: ['Music volume', 'တေးဂီတ အသံ', 'ระดับเสียงเพลง'],
    musicDuck: ['Lower music while speaking', 'စကားပြောချိန် တေးဂီတ အသံ လျှော့ရန်', 'ลดเสียงเพลงขณะพูด'],
    listen: ['Listen', 'နားထောင်ရန်', 'ฟัง'], stop: ['Stop', 'ရပ်ရန်', 'หยุด'],
    musicPaid: ['Background music is part of paid plans.', 'နောက်ခံ တေးဂီတသည် Paid plan တွင် ပါဝင်သည်။', 'เพลงประกอบมีในแพ็กเกจแบบชำระเงิน'],
    mood_calm: ['Calm', 'အေးဆေး', 'สงบ'], mood_suspense: ['Suspense', 'ရင်ခုန်', 'ระทึก'], mood_epic: ['Epic', 'ခမ်းနား', 'ยิ่งใหญ่'], mood_sad: ['Sad', 'ဝမ်းနည်း', 'เศร้า'],
    mood_happy: ['Happy', 'ပျော်ရွှင်', 'สนุก'], mood_action: ['Action', 'အက်ရှင်', 'แอ็กชัน'], mood_horror: ['Horror', 'ကြောက်စရာ', 'สยองขวัญ'], mood_romantic: ['Romantic', 'အချစ်', 'โรแมนติก'],
    // Post kit
    postKit: ['Post captions', 'Post စာသားများ', 'แคปชันโพสต์'],
    postKitHint: ['Ready to copy for each platform. Written from your video’s script, without spoilers.', 'Platform တစ်ခုချင်းအတွက် copy ကူးရုံပါ။ သင့်ဗီဒီယို စာမူမှ ရေးထားပြီး ဇာတ်သိမ်း မပေါက်ကြားပါ။', 'พร้อมคัดลอกสำหรับแต่ละแพลตฟอร์ม เขียนจากสคริปต์วิดีโอ ไม่สปอยล์'],
    writing: ['Writing captions for your video…', 'သင့်ဗီဒီယိုအတွက် caption များ ရေးနေသည်…', 'กำลังเขียนแคปชัน…'],
    waitingGoogle: ['Google AI is busy. Captions continue automatically.', 'Google AI အလုပ်များနေသည်။ Caption များ အလိုအလျောက် ဆက်ရေးပါမည်။', 'Google AI ไม่ว่าง แคปชันจะทำต่อเอง'],
    failed: ['Captions could not be written.', 'Caption မရေးနိုင်ပါ။', 'เขียนแคปชันไม่สำเร็จ'],
    tryAgain: ['Try again', 'ထပ်ကြိုးစားရန်', 'ลองอีกครั้ง'],
    copy: ['Copy', 'Copy', 'คัดลอก'], copied: ['Copied', 'Copy ကူးပြီး', 'คัดลอกแล้ว'], copyAll: ['Copy all', 'အားလုံး Copy', 'คัดลอกทั้งหมด'],
    title: ['Title', 'ခေါင်းစဉ်', 'ชื่อเรื่อง'], description: ['Description', 'ဖော်ပြချက်', 'คำอธิบาย'], tags: ['Tags', 'Tags', 'แท็ก'], caption: ['Caption', 'Caption', 'แคปชัน'],
    language: ['Language', 'ဘာသာစကား', 'ภาษา'],
    rewrite: ['Write new captions', 'Caption အသစ် ရေးရန်', 'เขียนแคปชันใหม่'],
    left: ['{n} left', '{n} ကြိမ် ကျန်', 'เหลือ {n} ครั้ง'],
    limitReached: ['You have used the new captions for this export. Export again for more.', 'ဤ export အတွက် caption အသစ် ရေးခွင့် ကုန်သွားပါပြီ။ ထပ် export လုပ်ပါ။', 'ใช้สิทธิ์เขียนแคปชันใหม่ของการส่งออกนี้ครบแล้ว'],
    chars: ['{n} characters', 'စာလုံး {n}', '{n} ตัวอักษร'],
    clip: ['Clip {n}', 'Clip {n}', 'คลิป {n}'],
    postKitPaid: ['Ready-made post captions are part of paid plans.', 'အသင့်ရေးပြီး Post caption များသည် Paid plan တွင် ပါဝင်သည်။', 'แคปชันโพสต์สำเร็จรูปมีในแพ็กเกจแบบชำระเงิน'],
    // Thumbnail
    thumbnail: ['Thumbnail', 'Thumbnail', 'ภาพปก'],
    thumbnailHint: ['Pick a frame, add a big title and download the cover image.', 'Frame တစ်ခု ရွေးပြီး ခေါင်းစဉ် အကြီး ထည့်ကာ cover ပုံ download လုပ်ပါ။', 'เลือกเฟรม ใส่ชื่อตัวใหญ่ แล้วดาวน์โหลดภาพปก'],
    frame: ['Frame', 'Frame', 'เฟรม'],
    headline: ['Headline', 'ခေါင်းစဉ်', 'พาดหัว'],
    layout: ['Layout', 'ပုံစံ', 'เลย์เอาต์'],
    layout_bottom: ['Bottom bar', 'အောက်ခြေ', 'แถบล่าง'], layout_center: ['Big center', 'အလယ် အကြီး', 'กลางจอ'], layout_left: ['Side', 'ဘေးဘက်', 'ด้านข้าง'],
    format: ['Size', 'အရွယ်', 'ขนาด'],
    format_yt: ['YouTube 16:9', 'YouTube 16:9', 'YouTube 16:9'], format_tt: ['TikTok / Reels 9:16', 'TikTok / Reels 9:16', 'TikTok / Reels 9:16'], format_fb: ['Facebook 1:1', 'Facebook 1:1', 'Facebook 1:1'],
    color: ['Color', 'အရောင်', 'สี'],
    withLogo: ['Add my logo', 'ကိုယ့် logo ထည့်ရန်', 'ใส่โลโก้ของฉัน'],
    downloadImage: ['Download image', 'ပုံ download', 'ดาวน์โหลดภาพ'],
    clipSource: ['Clip', 'Clip', 'คลิป'],
    thumbnailPaid: ['The thumbnail maker is part of paid plans.', 'Thumbnail ပြုလုပ်ခြင်းသည် Paid plan တွင် ပါဝင်သည်။', 'ตัวสร้างภาพปกมีในแพ็กเกจแบบชำระเงิน'],
    // Brand Kit page
    kitTitle: ['Brand Kit', 'Brand Kit', 'Brand Kit'],
    kitHint: ['Your logo and channel name, added to your exported videos. Set it once, used everywhere.', 'သင့် logo နှင့် channel အမည်ကို ထုတ်သော ဗီဒီယိုများတွင် ထည့်ပေးသည်။ တစ်ကြိမ် သတ်မှတ်ရုံဖြင့် နေရာတိုင်းတွင် သုံးပါမည်။', 'โลโก้และชื่อช่องของคุณ ใส่ในวิดีโอที่ส่งออก ตั้งครั้งเดียวใช้ได้ทุกที่'],
    logo: ['Logo', 'Logo', 'โลโก้'],
    logoHint: ['PNG with a transparent background looks best. Up to 5 MB.', 'နောက်ခံ အကြည် PNG က အကောင်းဆုံး။ 5 MB အထိ။', 'PNG พื้นหลังโปร่งใสดูดีที่สุด สูงสุด 5 MB'],
    uploadLogo: ['Upload logo', 'Logo တင်ရန်', 'อัปโหลดโลโก้'], replaceLogo: ['Replace', 'ပြောင်းရန်', 'เปลี่ยน'], removeLogo: ['Remove', 'ဖယ်ရန်', 'ลบ'],
    uploading: ['Uploading…', 'တင်နေသည်…', 'กำลังอัปโหลด…'],
    handle: ['Channel name', 'Channel အမည်', 'ชื่อช่อง'],
    handleHint: ['Shown on the outro card, and as the mark when you have no logo. e.g. @MyRecap', 'အဆုံးသတ် card တွင် ပြပြီး logo မရှိလျှင် mark အဖြစ် သုံးသည်။ ဥပမာ @MyRecap', 'แสดงบนการ์ดปิดท้าย และใช้แทนโลโก้เมื่อไม่มีโลโก้ เช่น @MyRecap'],
    outroLine: ['Outro follow line', 'အဆုံးသတ် Follow စာကြောင်း', 'ข้อความชวนติดตาม'],
    outroLineHint: ['Leave empty for “Follow for more” in your language.', 'ဗလာထားလျှင် “Follow လုပ်ထားပါ” ကို သင့်ဘာသာဖြင့် သုံးပါမည်။', 'เว้นว่างเพื่อใช้ “กดติดตาม” ตามภาษาของคุณ'],
    defaultsTitle: ['New projects start with', 'Project အသစ်များ စတင်မည့် ပုံစံ', 'โปรเจกต์ใหม่เริ่มด้วย'],
    preview: ['Preview', 'နမူနာ', 'ตัวอย่าง'],
    save: ['Save Brand Kit', 'Brand Kit သိမ်းရန်', 'บันทึก Brand Kit'], saved: ['Brand Kit saved', 'Brand Kit သိမ်းပြီးပါပြီ', 'บันทึก Brand Kit แล้ว'],
    logoSaved: ['Logo saved', 'Logo သိမ်းပြီးပါပြီ', 'บันทึกโลโก้แล้ว'], logoRemoved: ['Logo removed', 'Logo ဖယ်ပြီးပါပြီ', 'ลบโลโก้แล้ว'],
    kitPaidNote: ['Your plan does not add your logo to videos yet. You can set up the kit now; it is used once you upgrade.', 'သင့် Plan တွင် ကိုယ်ပိုင် logo ထည့်ခြင်း မပါသေးပါ။ Kit ကို ယခု ပြင်ဆင်ထားနိုင်ပြီး upgrade လုပ်သည်နှင့် သုံးပါမည်။', 'แพ็กเกจของคุณยังไม่ใส่โลโก้ในวิดีโอ ตั้งค่าไว้ก่อนได้ และจะใช้เมื่ออัปเกรด'],
} as const;

export type BrandWord = keyof typeof words;

export function useBrandText() {
    const { locale } = usePage<SharedData>().props;
    const index = locale === 'my' ? 1 : locale === 'th' ? 2 : 0;
    return (key: BrandWord, values: Record<string, string | number> = {}): string =>
        Object.entries(values).reduce<string>((text, [name, value]) => text.replace('{' + name + '}', String(value)), words[key][index]);
}
