import { usePage } from '@inertiajs/react';
import type { SharedData } from '@/types';

const words = {
    title: ['Profit & Loss', 'အရှုံးအမြတ်', 'กำไรขาดทุน'],
    subtitle: ['Money in, money out and what is left each month — with partner shares. All amounts in MMK.', 'လစဉ် ဝင်ငွေ၊ ကုန်ကျငွေနှင့် ကျန်ငွေ — partner ခွဲဝေမှုပါ။ ပမာဏအားလုံး MMK ဖြင့်။', 'เงินเข้า เงินออก และที่เหลือในแต่ละเดือน พร้อมส่วนแบ่งหุ้นส่วน ทุกยอดเป็น MMK'],
    refresh: ['Refresh', 'Refresh', 'รีเฟรช'],
    expenses: ['Running costs', 'ကုန်ကျစရိတ်များ', 'ค่าใช้จ่ายประจำ'],
    partnersBtn: ['Partners', 'Partner များ', 'หุ้นส่วน'],
    range: ['Months', 'လ အပိုင်းအခြား', 'ช่วงเดือน'],
    r_this: ['This month', 'ဤလ', 'เดือนนี้'], r_3: ['Last 3 months', 'နောက်ဆုံး ၃ လ', '3 เดือนล่าสุด'], r_6: ['Last 6 months', 'နောက်ဆုံး ၆ လ', '6 เดือนล่าสุด'],
    r_12: ['Last 12 months', 'နောက်ဆုံး ၁၂ လ', '12 เดือนล่าสุด'], r_year: ['This year', 'ဤနှစ်', 'ปีนี้'], r_custom: ['Custom', 'ကိုယ်တိုင်ရွေး', 'กำหนดเอง'],
    from: ['From', 'မှ', 'จาก'], to: ['To', 'အထိ', 'ถึง'],
    revenue: ['Revenue', 'ဝင်ငွေ', 'รายได้'], revenueHint: ['After refunds · {count} paying customers', 'Refund နုတ်ပြီး · ငွေပေးသူ {count} ဦး', 'หลังหักคืนเงิน · ลูกค้าที่จ่าย {count} ราย'],
    variable: ['Usage costs', 'အသုံးပြုမှု ကုန်ကျ', 'ต้นทุนการใช้งาน'], variableHint: ['AI {ai} · Storage {storage}', 'AI {ai} · Storage {storage}', 'AI {ai} · พื้นที่ {storage}'],
    fixed: ['Running costs', 'ပုံသေ ကုန်ကျ', 'ค่าใช้จ่ายประจำ'], fixedHint: ['Server, domain, mail and others', 'Server၊ domain၊ mail နှင့် အခြား', 'เซิร์ฟเวอร์ โดเมน อีเมล และอื่น ๆ'],
    net: ['Net profit', 'အသားတင် အမြတ်', 'กำไรสุทธิ'], loss: ['Net loss', 'အသားတင် အရှုံး', 'ขาดทุนสุทธิ'], margin: ['Margin {value}', 'Margin {value}', 'อัตรากำไร {value}'], noRevenue: ['No revenue yet', 'ဝင်ငွေ မရှိသေး', 'ยังไม่มีรายได้'],
    statement: ['Profit & loss statement', 'အရှုံးအမြတ် စာရင်း', 'งบกำไรขาดทุน'],
    income: ['Income', 'ဝင်ငွေ', 'รายรับ'], packageRevenue: ['Package sales', 'Package ရောင်းရငွေ', 'ขายแพ็กเกจ'], topupRevenue: ['Minute top-ups', 'မိနစ် top-up', 'เติมนาที'],
    refunds: ['Refunds', 'ပြန်အမ်းငွေ', 'คืนเงิน'], totalRevenue: ['Total revenue', 'စုစုပေါင်း ဝင်ငွေ', 'รายได้รวม'],
    costs: ['Costs', 'ကုန်ကျ', 'ต้นทุน'], aiPaid: ['AI — paying customers', 'AI — ငွေပေးသူများ', 'AI — ลูกค้าที่จ่าย'], aiFree: ['AI — free customers', 'AI — Free သုံးသူများ', 'AI — ลูกค้าฟรี'],
    aiCheck: ['AI — admin tests', 'AI — Admin စမ်းသပ်မှု', 'AI — การทดสอบของแอดมิน'], storage: ['R2 storage', 'R2 storage', 'พื้นที่ R2'], totalCosts: ['Total costs', 'စုစုပေါင်း ကုန်ကျ', 'ต้นทุนรวม'],
    monthly: ['By month', 'လအလိုက်', 'รายเดือน'], month: ['Month', 'လ', 'เดือน'], costsShort: ['Costs', 'ကုန်ကျ', 'ต้นทุน'], netShort: ['Net', 'အသားတင်', 'สุทธิ'],
    customersTitle: ['Free vs paying customers', 'Free နှင့် ငွေပေးသူ', 'ลูกค้าฟรีและที่จ่าย'],
    paidCustomers: ['Paying customers', 'ငွေပေးသူ', 'ลูกค้าที่จ่าย'], freeCustomers: ['Free customers using AI', 'AI သုံးသော Free user', 'ลูกค้าฟรีที่ใช้ AI'],
    perPaid: ['Revenue per paying customer', 'ငွေပေးသူ တစ်ဦး ပျမ်းမျှ ဝင်ငွေ', 'รายได้ต่อลูกค้าที่จ่าย'], aiPerPaid: ['AI cost per paying customer', 'ငွေပေးသူ တစ်ဦး AI ကုန်ကျ', 'ต้นทุน AI ต่อลูกค้าที่จ่าย'],
    aiPerFree: ['AI cost per free customer', 'Free user တစ်ဦး AI ကုန်ကျ', 'ต้นทุน AI ต่อลูกค้าฟรี'],
    freeNote: ['A customer counts as paying from the month of their first approved payment.', 'ပထမဆုံး payment approve ဖြစ်သည့်လမှစ၍ ငွေပေးသူအဖြစ် ရေတွက်သည်။', 'นับเป็นลูกค้าที่จ่ายตั้งแต่เดือนที่อนุมัติการชำระครั้งแรก'],
    packagesTitle: ['Revenue by package', 'Package အလိုက် ဝင်ငွေ', 'รายได้ตามแพ็กเกจ'], payments: ['{count} payments', '{count} ကြိမ်', '{count} รายการ'], noPackages: ['No approved payments in these months.', 'ဤလများတွင် approve ဖြစ်သော payment မရှိပါ။', 'ไม่มีการชำระที่อนุมัติในเดือนเหล่านี้'],
    sharesTitle: ['Partner shares', 'Partner ခွဲဝေမှု', 'ส่วนแบ่งหุ้นส่วน'],
    sharesRange: ['These months', 'ရွေးထားသော လများ', 'เดือนที่เลือก'], sharesAll: ['All time · since {month}', 'စတင်ချိန် {month} မှ ယနေ့ထိ', 'ทั้งหมด · ตั้งแต่ {month}'],
    reserve: ['Kept in the business ({value})', 'လုပ်ငန်းအတွက် ချန်ထား ({value})', 'เก็บไว้ในธุรกิจ ({value})'], distributable: ['To share', 'ခွဲဝေရန်', 'แบ่งได้'],
    lossNoShare: ['There is no profit to share yet. A loss is not shared.', 'ခွဲဝေရန် အမြတ် မရှိသေးပါ။ အရှုံးကို မခွဲဝေပါ။', 'ยังไม่มีกำไรให้แบ่ง ขาดทุนไม่นำมาแบ่ง'],
    share: ['Share', 'ရရှိမည်', 'ส่วนแบ่ง'], earned: ['Earned', 'ရထိုက်', 'ได้รับ'], paidOut: ['Taken out', 'ထုတ်ယူပြီး', 'ถอนแล้ว'], available: ['Available', 'ထုတ်ယူနိုင်', 'ถอนได้'],
    overdrawn: ['Taken out more than earned', 'ရထိုက်ငွေထက် ပိုထုတ်ထား', 'ถอนเกินส่วนที่ได้'],
    noPartners: ['Add the partners and their shares to see how the profit is split.', 'အမြတ်ခွဲဝေမှု ကြည့်ရန် Partner များနှင့် ရာခိုင်နှုန်းကို ထည့်ပါ။', 'เพิ่มหุ้นส่วนและสัดส่วนเพื่อดูการแบ่งกำไร'],
    setupPartners: ['Set up partners', 'Partner သတ်မှတ်ရန်', 'ตั้งค่าหุ้นส่วน'],
    recordPayout: ['Record payout', 'ထုတ်ယူငွေ မှတ်ရန်', 'บันทึกการถอน'], payoutsTitle: ['Payout history', 'ထုတ်ယူငွေ မှတ်တမ်း', 'ประวัติการถอน'], noPayouts: ['No payouts recorded yet.', 'ထုတ်ယူငွေ မှတ်တမ်း မရှိသေးပါ။', 'ยังไม่มีการถอน'],
    expensesTitle: ['Running costs', 'ကုန်ကျစရိတ်များ', 'ค่าใช้จ่ายประจำ'], expensesHint: ['Costs the system cannot see: server, domain, mail, marketing, salary and others. Monthly costs count in every month they run; one-time costs count in their month.', 'System က မသိနိုင်သော ကုန်ကျစရိတ်များ — server၊ domain၊ mail၊ marketing၊ လစာ နှင့် အခြား။ လစဉ် ကုန်ကျမှုကို သက်တမ်းရှိသော လတိုင်း ရေတွက်ပြီး တစ်ကြိမ်တည်း ကုန်ကျမှုကို ထိုလတွင် ရေတွက်သည်။', 'ค่าใช้จ่ายที่ระบบมองไม่เห็น: เซิร์ฟเวอร์ โดเมน อีเมล การตลาด เงินเดือน และอื่น ๆ รายเดือนนับทุกเดือนที่ใช้ ครั้งเดียวนับในเดือนนั้น'],
    addExpense: ['Add cost', 'ကုန်ကျစရိတ် ထည့်ရန်', 'เพิ่มค่าใช้จ่าย'], editExpense: ['Edit cost', 'ကုန်ကျစရိတ် ပြင်ရန်', 'แก้ไขค่าใช้จ่าย'], noExpenses: ['No running costs yet.', 'ကုန်ကျစရိတ် မထည့်ရသေးပါ။', 'ยังไม่มีค่าใช้จ่าย'],
    name: ['Name', 'အမည်', 'ชื่อ'], namePlaceholder: ['e.g. VPS server', 'ဥပမာ VPS server', 'เช่น เซิร์ฟเวอร์ VPS'], category: ['Category', 'အမျိုးအစား', 'หมวด'],
    amount: ['Amount', 'ပမာဏ', 'จำนวน'], currency: ['Currency', 'ငွေကြေး', 'สกุลเงิน'], recurrence: ['How often', 'ကုန်ကျပုံ', 'ความถี่'],
    monthlyCost: ['Every month', 'လစဉ်', 'ทุกเดือน'], once: ['One time', 'တစ်ကြိမ်တည်း', 'ครั้งเดียว'], startMonth: ['From month', 'စတင်သည့်လ', 'ตั้งแต่เดือน'], endMonth: ['Until month', 'ရပ်သည့်လ', 'ถึงเดือน'],
    ongoing: ['Leave empty while it is still running', 'ဆက်ကုန်နေသေးလျှင် ဗလာထားပါ', 'เว้นว่างหากยังใช้อยู่'], date: ['Date', 'ရက်စွဲ', 'วันที่'], note: ['Note', 'မှတ်ချက်', 'หมายเหตุ'],
    perMonth: ['/ month', '/ လ', '/ เดือน'], running: ['Running', 'ကုန်ကျနေ', 'กำลังใช้'], ended: ['Ended', 'ရပ်ပြီး', 'สิ้นสุด'], approx: ['≈ {value}', '≈ {value}', '≈ {value}'],
    save: ['Save', 'သိမ်းရန်', 'บันทึก'], cancel: ['Cancel', 'မလုပ်တော့ပါ', 'ยกเลิก'], delete: ['Delete', 'ဖျက်ရန်', 'ลบ'], edit: ['Edit', 'ပြင်ရန်', 'แก้ไข'], close: ['Close', 'ပိတ်ရန်', 'ปิด'],
    deleteConfirm: ['Delete “{name}”? Reports will no longer count it.', '“{name}” ကို ဖျက်မလား? Report များတွင် ထပ်မတွက်တော့ပါ။', 'ลบ “{name}”? รายงานจะไม่นับอีก'],
    partnersTitle: ['Partners & profit share', 'Partner နှင့် အမြတ်ခွဲဝေမှု', 'หุ้นส่วนและส่วนแบ่งกำไร'],
    partnersHint: ['First a part of the profit can be kept in the business, then the rest is split by each partner’s share. Shares must add up to 100%.', 'အမြတ်ထဲမှ တစ်စိတ်တစ်ပိုင်းကို လုပ်ငန်းအတွက် အရင်ချန်ထားနိုင်ပြီး ကျန်ငွေကို partner တစ်ဦးချင်း ရာခိုင်နှုန်းအတိုင်း ခွဲဝေသည်။ ရာခိုင်နှုန်း စုစုပေါင်း 100% ဖြစ်ရမည်။', 'กันกำไรบางส่วนไว้ในธุรกิจก่อน แล้วแบ่งที่เหลือตามสัดส่วนของหุ้นส่วน สัดส่วนรวมต้องเป็น 100%'],
    reservePercent: ['Keep in the business', 'လုပ်ငန်းအတွက် ချန်ထားမည်', 'เก็บไว้ในธุรกิจ'], partner: ['Partner', 'Partner', 'หุ้นส่วน'], percent: ['Share %', 'ရာခိုင်နှုန်း', 'สัดส่วน %'],
    addPartner: ['Add partner', 'Partner ထည့်ရန်', 'เพิ่มหุ้นส่วน'], remove: ['Remove', 'ဖယ်ရန်', 'ลบ'], totalShare: ['Total {value}', 'စုစုပေါင်း {value}', 'รวม {value}'], mustBe100: ['Must be 100%', '100% ဖြစ်ရမည်', 'ต้องเป็น 100%'],
    partnerPlaceholder: ['Partner name', 'Partner အမည်', 'ชื่อหุ้นส่วน'],
    payoutTitle: ['Record a payout', 'ထုတ်ယူငွေ မှတ်ရန်', 'บันทึกการถอน'], payoutHint: ['Money a partner took out. It lowers that partner’s available balance, not the profit.', 'Partner တစ်ဦး ထုတ်ယူသွားသော ငွေ။ ထို partner ၏ ထုတ်ယူနိုင်ငွေကို လျှော့ပြီး အမြတ်ကို မပြောင်းပါ။', 'เงินที่หุ้นส่วนถอนออกไป ลดยอดที่ถอนได้ของหุ้นส่วนนั้น ไม่ลดกำไร'],
    amountMmk: ['Amount (MMK)', 'ပမာဏ (MMK)', 'จำนวน (MMK)'], paidOn: ['Paid on', 'ထုတ်ယူသည့်ရက်', 'วันที่ถอน'], deletePayout: ['Delete this payout?', 'ဤထုတ်ယူငွေ မှတ်တမ်းကို ဖျက်မလား?', 'ลบรายการถอนนี้?'],
    saved: ['Saved', 'သိမ်းပြီးပါပြီ', 'บันทึกแล้ว'], deleted: ['Deleted', 'ဖျက်ပြီးပါပြီ', 'ลบแล้ว'], error: ['Something went wrong. Try again.', 'မအောင်မြင်ပါ။ ပြန်စမ်းပါ။', 'เกิดข้อผิดพลาด ลองอีกครั้ง'],
    ratesMissing: ['Some amounts are in {currencies} but no exchange rate is set, so they count as 0. Set the rates in AI & Storage Costs → Prices & Rates.', '{currencies} ဖြင့် ပမာဏအချို့ ရှိသော်လည်း ငွေလဲနှုန်း မထည့်ရသေးသောကြောင့် 0 ဟု တွက်ထားသည်။ AI & Storage Costs → စျေးနှုန်းနှင့် ငွေလဲနှုန်း တွင် ထည့်ပါ။', 'บางยอดเป็น {currencies} แต่ยังไม่ได้ตั้งอัตราแลกเปลี่ยนจึงนับเป็น 0 ตั้งค่าที่ AI & Storage Costs → ราคาและอัตรา'],
    missingModels: ['AI prices are missing for {models}, so their cost counts as 0.', '{models} အတွက် AI စျေး မထည့်ရသေးသောကြောင့် ကုန်ကျငွေကို 0 ဟု တွက်ထားသည်။', 'ยังไม่มีราคา AI สำหรับ {models} จึงนับต้นทุนเป็น 0'],
    openCosts: ['Open AI costs', 'AI Costs ဖွင့်ရန်', 'เปิดต้นทุน AI'],
    storageNote: ['Storage is estimated from the files stored each day.', 'Storage ကို နေ့စဉ် သိမ်းထားသော ဖိုင်ပမာဏမှ ခန့်မှန်းသည်။', 'พื้นที่จัดเก็บประมาณจากไฟล์ที่เก็บในแต่ละวัน'],
    timesIn: ['Months in {zone}', 'အချိန်ဇုန် {zone}', 'เดือนตามเวลา {zone}'],
    cat_server: ['Server', 'Server', 'เซิร์ฟเวอร์'], cat_domain: ['Domain', 'Domain', 'โดเมน'], cat_mail: ['Mail', 'Mail', 'อีเมล'], cat_marketing: ['Marketing', 'Marketing', 'การตลาด'], cat_salary: ['Salary', 'လစာ', 'เงินเดือน'], cat_other: ['Other', 'အခြား', 'อื่น ๆ'],
    byCategory: ['Running costs by category', 'အမျိုးအစားအလိုက် ကုန်ကျ', 'ค่าใช้จ่ายตามหมวด'],
} as const;

export type ProfitWord = keyof typeof words;

export function useProfitText() {
    const { locale } = usePage<SharedData>().props;
    const index = locale === 'my' ? 1 : locale === 'th' ? 2 : 0;
    const t = (key: ProfitWord | string, vars: Record<string, string | number> = {}) => {
        const entry = (words as Record<string, readonly string[]>)[key];
        let text = entry ? entry[index] : key;
        for (const [name, value] of Object.entries(vars)) text = text.replaceAll('{' + name + '}', String(value));
        return text;
    };
    return { t, locale, lang: locale === 'my' ? 'my-MM' : locale === 'th' ? 'th-TH' : 'en-US' };
}
