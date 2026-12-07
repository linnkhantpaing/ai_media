import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import type { SharedData } from '@/types';

const words = {
    title: ['Media Library', 'မီဒီယာ စာကြည့်တိုက်', 'คลังสื่อ'],
    subtitle: ['Find, save and send any source video to Studio.', 'ဗီဒီယို source မှန်သမျှကို ရှာ၊ သိမ်း၊ Studio သို့ ပို့ပါ။', 'ค้นหา บันทึก และส่งวิดีโอต้นฉบับไปยัง Studio'],
    powered: ['Powered by YouTube · Internet Archive', 'YouTube · Internet Archive မှ', 'ข้อมูลจาก YouTube · Internet Archive'],
    saved: ['Saved', 'သိမ်းထားသည်', 'บันทึกไว้'], search: ['Search', 'ရှာရန်', 'ค้นหา'],
    searchPlaceholder: ['Search movies, series, football, Dhamma…', 'ရုပ်ရှင်၊ စီးရီး၊ ဘောလုံး၊ ဓမ္မ ရှာရန်…', 'ค้นหาหนัง ซีรีส์ ฟุตบอล ธรรมะ…'],
    allSources: ['All sources', 'Source အားလုံး', 'ทุกแหล่ง'], sourceYoutube: ['YouTube', 'YouTube', 'YouTube'], sourceArchive: ['Free Classics', 'Free Classics', 'หนังคลาสสิกฟรี'],
    recent: ['Recent searches', 'မကြာသေးမီ ရှာဖွေမှုများ', 'ค้นหาล่าสุด'], clearRecent: ['Clear', 'ရှင်းရန်', 'ล้าง'],
    tab_trending: ['Trending', 'Trending', 'มาแรง'], tab_movies: ['Movies', 'ရုပ်ရှင်', 'ภาพยนตร์'], tab_series: ['Series & Drama', 'စီးရီး / ဒရာမာ', 'ซีรีส์และละคร'],
    tab_anime: ['Anime', 'Anime', 'อนิเมะ'], tab_football: ['Football', 'ဘောလုံး', 'ฟุตบอล'], tab_dhamma: ['Dhamma', 'ဓမ္မ', 'ธรรมะ'], tab_recaps: ['Best Recaps', 'Recap ကောင်းများ', 'สรุปยอดนิยม'],
    tab_free: ['Free Classics', 'Free Classics', 'หนังคลาสสิกฟรี'], tab_saved: ['Saved', 'သိမ်းထားသည်', 'บันทึกไว้'],
    country: ['Country', 'နိုင်ငံ', 'ประเทศ'], length: ['Length', 'အရှည်', 'ความยาว'], uploaded: ['Uploaded', 'တင်ချိန်', 'อัปโหลด'], sort: ['Sort', 'စီရန်', 'เรียง'],
    c_world: ['Worldwide', 'ကမ္ဘာတစ်ဝှမ်း', 'ทั่วโลก'], c_MM: ['Myanmar', 'မြန်မာ', 'เมียนมา'], c_TH: ['Thailand', 'ထိုင်း', 'ไทย'], c_US: ['United States', 'အမေရိကန်', 'สหรัฐฯ'], c_GB: ['United Kingdom', 'ယူကေ', 'สหราชอาณาจักร'],
    c_IN: ['India', 'အိန္ဒိယ', 'อินเดีย'], c_JP: ['Japan', 'ဂျပန်', 'ญี่ปุ่น'], c_KR: ['South Korea', 'တောင်ကိုရီးယား', 'เกาหลีใต้'], c_HK: ['Hong Kong', 'ဟောင်ကောင်', 'ฮ่องกง'], c_TW: ['Taiwan', 'ထိုင်ဝမ်', 'ไต้หวัน'],
    c_PH: ['Philippines', 'ဖိလစ်ပိုင်', 'ฟิลิปปินส์'], c_ID: ['Indonesia', 'အင်ဒိုနီးရှား', 'อินโดนีเซีย'], c_VN: ['Vietnam', 'ဗီယက်နမ်', 'เวียดนาม'],
    l_any: ['Any', 'အားလုံး', 'ทั้งหมด'], l_short: ['Short (< 4 min)', 'တို (< ၄ မိနစ်)', 'สั้น (< 4 นาที)'], l_medium: ['Medium (4–20 min)', 'အလယ် (၄–၂၀ မိနစ်)', 'กลาง (4–20 นาที)'],
    l_long: ['Long (> 20 min)', 'ရှည် (> ၂၀ မိနစ်)', 'ยาว (> 20 นาที)'], l_full: ['Full length (> 60 min)', 'အပြည့် (> ၆၀ မိနစ်)', 'เต็มเรื่อง (> 60 นาที)'],
    u_any: ['Any time', 'အချိန်မရွေး', 'ทุกเวลา'], u_today: ['Today', 'ယနေ့', 'วันนี้'], u_week: ['This week', 'ဒီအပတ်', 'สัปดาห์นี้'], u_month: ['This month', 'ဒီလ', 'เดือนนี้'], u_year: ['This year', 'ဒီနှစ်', 'ปีนี้'],
    s_relevance: ['Relevance', 'ကိုက်ညီမှု', 'เกี่ยวข้อง'], s_views: ['Most viewed', 'ကြည့်ရှုမှု အများဆုံး', 'ดูมากที่สุด'], s_newest: ['Newest', 'အသစ်ဆုံး', 'ใหม่ที่สุด'], s_rated: ['Top rated', 'အကြိုက်အများဆုံး', 'คะแนนสูงสุด'],
    s_title: ['Title', 'ခေါင်းစဉ်', 'ชื่อเรื่อง'], s_length: ['Length', 'အရှည်', 'ความยาว'], s_downloads: ['Most downloaded', 'Download အများဆုံး', 'ดาวน์โหลดมากที่สุด'],
    fitsMine: ['Fits my plan', 'Plan နှင့် ကိုက်တာပဲ', 'เข้ากับแพ็กเกจ'], freeReuse: ['Free to reuse', 'အခမဲ့ ပြန်သုံးခွင့်', 'ใช้ซ้ำได้ฟรี'], clearFilters: ['Clear filters', 'Filter ရှင်းရန်', 'ล้างตัวกรอง'],
    filters: ['Filters', 'Filter များ', 'ตัวกรอง'], apply: ['Apply', 'အသုံးပြုရန်', 'ใช้'],
    hotNow: ['Hot now', 'ယခု Hot', 'มาแรงตอนนี้'], updatedAgo: ['updated {time}', '{time} က update', 'อัปเดต {time}'], worldMix: ['Worldwide mix', 'ကမ္ဘာ့ trending ပေါင်း', 'รวมทั่วโลก'],
    picks: ["Editor's Picks", 'Editor ရွေးချယ်ချက်', 'คัดเลือกโดยบรรณาธิการ'], pick: ['Pick', 'Pick', 'เลือก'],
    popular: ['Popular', 'လူကြိုက်များ', 'ยอดนิยม'], resultsFor: ['Search results for “{q}”', '“{q}” အတွက် ရှာဖွေမှု ရလဒ်များ', 'ผลการค้นหาสำหรับ “{q}”'],
    showing: ['Showing {count} results', 'ရလဒ် {count} ခု', 'แสดง {count} รายการ'], loadMore: ['Load more', 'ထပ်ကြည့်ရန်', 'โหลดเพิ่ม'],
    endOfList: ["That's everything for this search", 'ဒီရှာဖွေမှုအတွက် ဒါအကုန်ပါပဲ', 'แสดงครบแล้วสำหรับการค้นหานี้'], searchYoutube: ['Search YouTube for more', 'YouTube တွင် ထပ်ရှာရန်', 'ค้นหาเพิ่มใน YouTube'],
    footer: ['Videos from YouTube. Free Classics from the Internet Archive (public domain).', 'ဗီဒီယိုများ YouTube မှ။ Free Classics များ Internet Archive (public domain) မှ။', 'วิดีโอจาก YouTube หนังคลาสสิกฟรีจาก Internet Archive (สาธารณสมบัติ)'],
    views: ['{n} views', 'ကြည့်ရှုမှု {n}', 'ดู {n} ครั้ง'], downloads: ['{n} downloads', 'Download {n}', 'ดาวน์โหลด {n}'],
    agoMinute: ['{n} min ago', '{n} မိနစ်က', '{n} นาทีที่แล้ว'], agoHour: ['{n} hours ago', '{n} နာရီက', '{n} ชั่วโมงที่แล้ว'], agoDay: ['{n} days ago', '{n} ရက်က', '{n} วันที่แล้ว'],
    agoWeek: ['{n} weeks ago', '{n} ပတ်က', '{n} สัปดาห์ที่แล้ว'], agoMonth: ['{n} months ago', '{n} လက', '{n} เดือนที่แล้ว'], agoYear: ['{n} years ago', '{n} နှစ်က', '{n} ปีที่แล้ว'],
    fits: ['Fits your plan', 'သင့် Plan နှင့် ကိုက်သည်', 'เข้ากับแพ็กเกจ'], needsMin: ['Needs {need} min · {left} left', '{need} မိနစ် လို · {left} ကျန်', 'ต้องใช้ {need} นาที · เหลือ {left}'],
    tooLong: ['Over your plan’s {max}-min limit', 'Plan ၏ {max} မိနစ် ကန့်သတ်ချက် ကျော်', 'เกินขีดจำกัด {max} นาทีของแพ็กเกจ'], notInPlan: ['{workflow} not in plan', '{workflow} Plan တွင် မပါ', '{workflow} ไม่อยู่ในแพ็กเกจ'],
    noPlan: ['Choose a plan to start', 'စတင်ရန် Plan ရွေးပါ', 'เลือกแพ็กเกจเพื่อเริ่ม'], buyMinutes: ['Buy minutes', 'မိနစ် ဝယ်ရန်', 'ซื้อนาที'], upgrade: ['Upgrade', 'Upgrade', 'อัปเกรด'], viewPlans: ['View Plans', 'Plan များ ကြည့်ရန်', 'ดูแพ็กเกจ'],
    made: ['Already made', 'လုပ်ပြီးသား', 'ทำแล้ว'], liveBadge: ['Live', 'Live', 'ไลฟ์'], upcoming: ['Upcoming', 'မကြာမီ', 'เร็ว ๆ นี้'], liveHint: ['Can be used after it ends', 'ပြီးဆုံးပြီးမှ သုံးနိုင်သည်', 'ใช้ได้หลังจบ'],
    cc: ['CC', 'CC', 'CC'], publicDomain: ['Public domain', 'Public domain', 'สาธารณสมบัติ'],
    preview: ['Preview', 'ကြည့်ရန်', 'ดูตัวอย่าง'], send: ['Send to Studio', 'Studio သို့ ပို့ရန်', 'ส่งไปยัง Studio'], save: ['Save', 'သိမ်းရန်', 'บันทึก'], unsave: ['Saved', 'သိမ်းထားသည်', 'บันทึกแล้ว'],
    savedToast: ['Saved to your library', 'သင့် Library တွင် သိမ်းပြီး', 'บันทึกลงคลังแล้ว'], removedToast: ['Removed from saved', 'သိမ်းထားမှုမှ ဖယ်ပြီး', 'นำออกจากที่บันทึกแล้ว'],
    openSource: ['Open on {site}', '{site} တွင် ဖွင့်ရန်', 'เปิดใน {site}'], copyLink: ['Copy link', 'Link ကူးရန်', 'คัดลอกลิงก์'], copied: ['Link copied', 'Link ကူးပြီး', 'คัดลอกลิงก์แล้ว'],
    description: ['Description', 'ဖော်ပြချက်', 'คำอธิบาย'], showMore: ['Show more', 'ပိုကြည့်ရန်', 'แสดงเพิ่ม'], showLess: ['Show less', 'လျှော့ပြရန်', 'แสดงน้อยลง'],
    canDo: ['What you can do with this video', 'ဤဗီဒီယိုဖြင့် လုပ်နိုင်သည်များ', 'สิ่งที่ทำได้กับวิดีโอนี้'], fitsUses: ['Fits · uses {need} of {left} min', 'ကိုက်သည် · {left} မိနစ်ထဲမှ {need} သုံးမည်', 'เข้ากัน · ใช้ {need} จาก {left} นาที'], fitsShort: ['Fits', 'ကိုက်သည်', 'เข้ากัน'],
    lic_standard: ['Standard YouTube licence', 'ပုံမှန် YouTube licence', 'สัญญาอนุญาต YouTube มาตรฐาน'], lic_cc: ['Creative Commons (CC BY) — credit the creator', 'Creative Commons (CC BY) — မူရင်းဖန်တီးသူကို credit ပေးပါ', 'ครีเอทีฟคอมมอนส์ (CC BY) — ให้เครดิตผู้สร้าง'],
    lic_public_domain: ['Public domain — free to use', 'Public domain — လွတ်လပ်စွာ သုံးနိုင်', 'สาธารณสมบัติ — ใช้ได้อิสระ'],
    todoTitle: ['Your to-do', 'သင့် လုပ်ရန်', 'สิ่งที่ต้องทำ'], st_todo: ['To do', 'လုပ်ရန်', 'ต้องทำ'], st_progress: ['In progress', 'လုပ်နေ', 'กำลังทำ'], st_done: ['Done', 'ပြီးပြီ', 'เสร็จแล้ว'], st_all: ['All', 'အားလုံး', 'ทั้งหมด'],
    note: ['Note', 'မှတ်စု', 'โน้ต'], notePlaceholder: ['e.g. Recap in Burmese, storyteller style, keep the ending hidden.', 'ဥပမာ — မြန်မာလို Recap၊ storyteller style၊ ဇာတ်သိမ်း မပြောရ။', 'เช่น สรุปเป็นภาษาพม่า สไตล์เล่าเรื่อง ไม่เปิดตอนจบ'], noteSaved: ['Saved', 'သိမ်းပြီး', 'บันทึกแล้ว'],
    moreLike: ['More like this', 'ဆင်တူများ', 'เพิ่มเติมแบบนี้'], openProject: ['Open project', 'Project ဖွင့်ရန်', 'เปิดโปรเจกต์'], makeAnother: ['Make another', 'နောက်တစ်ခု လုပ်ရန်', 'สร้างอีกอัน'],
    sendTitle: ['Send to Studio', 'Studio သို့ ပို့ရန်', 'ส่งไปยัง Studio'], chooseWhat: ['Choose what to create', 'ဖန်တီးလိုသည့် အမျိုးအစား ရွေးပါ', 'เลือกสิ่งที่จะสร้าง'],
    wf_movie: ['Summarize a Long Movie', 'ရုပ်ရှင်ရှည် အနှစ်ချုပ်ရန်', 'สรุปภาพยนตร์ยาว'], wf_translate: ['Translate an Existing Recap', 'ရှိပြီးသား Recap ဘာသာပြန်ရန်', 'แปลสรุปที่มีอยู่'], wf_subtitles: ['Subtitles', 'စာတန်းထိုး', 'คำบรรยาย'], wf_shorts: ['Shorts Maker', 'Shorts Maker', 'Shorts Maker'],
    usage: ['This video is {length}. It will use about {need} minutes of your {workflow} minutes ({left} left).', 'ဤဗီဒီယိုသည် {length} ကြာသည်။ သင့် {workflow} မိနစ်မှ {need} မိနစ်ခန့် သုံးမည် ({left} ကျန်)။', 'วิดีโอนี้ยาว {length} จะใช้ประมาณ {need} นาทีจากนาที {workflow} ของคุณ (เหลือ {left})'],
    usageUnlimited: ['This video is {length}.', 'ဤဗီဒီယိုသည် {length} ကြာသည်။', 'วิดีโอนี้ยาว {length}'],
    alreadyMade: ['You already made a project from this video.', 'ဤဗီဒီယိုမှ project တစ်ခု လုပ်ပြီးသား ရှိသည်။', 'คุณเคยสร้างโปรเจกต์จากวิดีโอนี้แล้ว'],
    cancel: ['Cancel', 'မလုပ်တော့ပါ', 'ยกเลิก'], continue: ['Continue to Studio', 'Studio သို့ ဆက်သွားရန်', 'ไปที่ Studio'], importing: ['Importing… you can keep browsing', 'Import လုပ်နေသည်… ဆက်ကြည့်နိုင်သည်', 'กำลังนำเข้า… เรียกดูต่อได้'],
    pro: ['PRO', 'PRO', 'PRO'],
    previous: ['Previous', 'ယခင်', 'ก่อนหน้า'], next: ['Next', 'နောက်သို့', 'ถัดไป'],
    clearSearch: ['Clear search', 'ရှာထားတာ ဖျက်ရန်', 'ล้างการค้นหา'], noMatch: ['No match', 'မတွေ့ပါ', 'ไม่พบ'],
    loading: ['Loading', 'ဖွင့်နေသည်', 'กำลังโหลด'], browseLibrary: ['Browse the library', 'စာကြည့်တိုက်ကို ကြည့်ရန်', 'เลือกดูคลัง'],
    todoWaiting: ['{n} waiting to start', 'စရန် {n} ခု ကျန်နေသည်', 'รอเริ่ม {n} รายการ'],
    todoWaitingHint: ['Videos you saved to make. Click to see them and send one to Studio.', 'လုပ်ရန် သိမ်းထားသော ဗီဒီယိုများ။ နှိပ်ပြီး ကြည့်ကာ Studio သို့ ပို့ပါ။', 'วิดีโอที่บันทึกไว้เพื่อทำ คลิกเพื่อดูและส่งไปยัง Studio'],
    progressWaiting: ['{n} in progress', 'လုပ်ဆောင်ဆဲ {n} ခု', 'กำลังทำ {n} รายการ'],
    progressWaitingHint: ['Videos you are working on. Mark them done when finished.', 'လုပ်နေဆဲ ဗီဒီယိုများ။ ပြီးလျှင် ပြီးပြီ ဟု မှတ်ပါ။', 'วิดีโอที่กำลังทำ ทำเสร็จแล้วให้ทำเครื่องหมายว่าเสร็จ'],
    nothingFits: ['This video does not fit your plan yet — buy minutes or choose a shorter video.', 'ဤဗီဒီယိုသည် သင့် Plan နှင့် မကိုက်သေးပါ — မိနစ်ဝယ်ပါ သို့မဟုတ် ပိုတိုသော ဗီဒီယို ရွေးပါ။', 'วิดีโอนี้ยังไม่เข้ากับแพ็กเกจ — ซื้อนาทีหรือเลือกวิดีโอที่สั้นกว่า'],
    savedEmpty: ['Save videos you want to work on — they will wait for you here.', 'လုပ်ချင်သော ဗီဒီယိုများကို သိမ်းထားပါ — ဒီနေရာတွင် စောင့်နေပါမည်။', 'บันทึกวิดีโอที่อยากทำ — จะรออยู่ที่นี่'], browseTrending: ['Browse Trending', 'Trending ကြည့်ရန်', 'ดูมาแรง'],
    markAs: ['Mark as…', 'အဖြစ် သတ်မှတ်…', 'ทำเครื่องหมายเป็น…'], remove: ['Remove from saved', 'သိမ်းထားမှုမှ ဖယ်ရန်', 'นำออกจากที่บันทึก'], selectedCount: ['{n} selected', '{n} ခု ရွေးထား', 'เลือก {n} รายการ'],
    continueWhere: ['Continue where you left off', 'ရပ်ထားခဲ့သည့်နေရာမှ ဆက်ရန်', 'ทำต่อจากที่ค้างไว้'],
    freeBanner: ['Public-domain films — the copyright has expired, so you can recap, translate and publish them freely.', 'Public-domain ရုပ်ရှင်များ — copyright သက်တမ်းကုန်ပြီးဖြစ်၍ Recap၊ ဘာသာပြန်နှင့် ထုတ်ဝေခြင်းကို လွတ်လပ်စွာ လုပ်နိုင်သည်။', 'ภาพยนตร์สาธารณสมบัติ — ลิขสิทธิ์หมดแล้ว สรุป แปล และเผยแพร่ได้อย่างอิสระ'],
    decade: ['Decade', 'ဆယ်စုနှစ်', 'ทศวรรษ'], anyDecade: ['Any decade', 'ဆယ်စုနှစ် အားလုံး', 'ทุกทศวรรษ'], genre: ['Genre', 'အမျိုးအစား', 'ประเภท'], anyGenre: ['Any genre', 'အမျိုးအစား အားလုံး', 'ทุกประเภท'],
    noResults: ['Nothing found for “{q}”.', '“{q}” အတွက် မတွေ့ပါ။', 'ไม่พบ “{q}”'], noResultsHint: ['Try fewer words or loosen your filters.', 'စကားလုံး လျှော့ပါ သို့မဟုတ် filter ကို ဖြေလျှော့ပါ။', 'ลองใช้คำน้อยลงหรือผ่อนตัวกรอง'], nothingHere: ['Nothing here yet.', 'ဒီမှာ မရှိသေးပါ။', 'ยังไม่มีรายการ'],
    tryWorld: ['Try Worldwide', 'ကမ္ဘာတစ်ဝှမ်း ကြည့်ရန်', 'ลองทั่วโลก'],
    notReadyTitle: ['Media Library is getting ready.', 'Media Library ပြင်ဆင်နေဆဲ ဖြစ်သည်။', 'คลังสื่อกำลังเตรียมพร้อม'], notReadyText: ['YouTube tabs will open soon. Free Classics are available now — public-domain films you can use freely.', 'YouTube tab များ မကြာမီ ဖွင့်ပါမည်။ Free Classics ကို ယခု သုံးနိုင်သည် — လွတ်လပ်စွာ သုံးနိုင်သော public-domain ရုပ်ရှင်များ။', 'แท็บ YouTube จะเปิดเร็ว ๆ นี้ ใช้หนังคลาสสิกฟรีได้แล้วตอนนี้'],
    openFree: ['Open Free Classics', 'Free Classics ဖွင့်ရန်', 'เปิดหนังคลาสสิกฟรี'],
    youtubeSoon: ['Sending YouTube videos to Studio is coming soon. Archive.org videos can be sent now, or upload your own file.', 'YouTube ဗီဒီယိုကို Studio သို့ ပို့ခြင်းကို မကြာမီ ဖွင့်ပေးပါမည်။ Archive.org ဗီဒီယိုများကို ယခု ပို့နိုင်သည်၊ သို့မဟုတ် ကိုယ်ပိုင် file ကို upload လုပ်ပါ။', 'การส่งวิดีโอ YouTube ไปยังสตูดิโอจะเปิดเร็ว ๆ นี้ ตอนนี้ส่งวิดีโอ Archive.org ได้ หรืออัปโหลดไฟล์ของคุณเอง'],
    limited: ["Today's new searches are used up. Showing saved results — new searches return tomorrow.", 'ယနေ့ ရှာဖွေမှု အသစ် ကုန်သွားပါပြီ။ သိမ်းထားသော ရလဒ်ကို ပြနေသည် — မနက်ဖြန် ပြန်ရှာနိုင်ပါမည်။', 'การค้นหาใหม่ของวันนี้หมดแล้ว แสดงผลที่บันทึกไว้ — ค้นหาใหม่ได้พรุ่งนี้'],
    networkError: ['Could not load.', 'ဖွင့်မရပါ။', 'โหลดไม่ได้'], retry: ['Retry', 'ပြန်စမ်းရန်', 'ลองใหม่'], unavailable: ['No longer available', 'မရနိုင်တော့ပါ', 'ไม่พร้อมใช้งานแล้ว'],
    error: ['Something went wrong. Try again.', 'မအောင်မြင်ပါ။ ပြန်စမ်းပါ။', 'เกิดข้อผิดพลาด ลองอีกครั้ง'], close: ['Close', 'ပိတ်ရန်', 'ปิด'],
    subs: ['{n} subscribers', 'Subscriber {n}', 'ผู้ติดตาม {n}'], likes: ['{n} likes', 'Like {n}', 'ถูกใจ {n}'], uploadedOn: ['Uploaded {date}', '{date} တွင် တင်', 'อัปโหลด {date}'],
    g_Action: ['Action', 'Action', 'แอ็กชัน'], g_Horror: ['Horror', 'သရဲ', 'สยองขวัญ'], g_Comedy: ['Comedy', 'ဟာသ', 'ตลก'], g_Romance: ['Romance', 'အချစ်', 'โรแมนติก'], g_Thriller: ['Thriller', 'သည်းထိတ်', 'ระทึกขวัญ'],
    'g_Sci-Fi': ['Sci-Fi', 'Sci-Fi', 'ไซไฟ'], g_Animation: ['Animation', 'Animation', 'แอนิเมชัน'], g_Family: ['Family', 'မိသားစု', 'ครอบครัว'], g_Thai: ['Thai', 'ထိုင်း', 'ไทย'], g_Korean: ['Korean', 'ကိုရီးယား', 'เกาหลี'],
    g_Chinese: ['Chinese', 'တရုတ်', 'จีน'], g_Indian: ['Indian', 'အိန္ဒိယ', 'อินเดีย'], g_Myanmar: ['Myanmar', 'မြန်မာ', 'เมียนมา'],
} as const;

export type LibraryWord = keyof typeof words;

export function useLibraryMediaText() {
    const { locale } = usePage<SharedData>().props;
    const index = locale === 'my' ? 1 : locale === 'th' ? 2 : 0;
    const t = useCallback((key: LibraryWord | string, vars: Record<string, string | number> = {}) => {
        const entry = (words as Record<string, readonly string[]>)[key];
        let text = entry ? entry[index] : key;
        for (const [name, value] of Object.entries(vars)) text = text.replaceAll('{' + name + '}', String(value));
        return text;
    }, [index]);
    return { t, locale, lang: locale === 'my' ? 'my-MM' : locale === 'th' ? 'th-TH' : 'en-US' };
}
