# ZATLAN — Version 2: Media Library (Customer side)

## 1. Approved scope — read this first

**Purpose:** a complete design and behaviour brief for the **Media Library**, a new customer-side page. Customers use it to find source videos for their work (movies, series, anime, football, Dhamma talks, popular recaps and free public-domain classics) without leaving ZATLAN, save them to a to-do list, and send any of them straight into a Studio workflow.

**What the user approved (2026-11-30):**
- Menu and page name: **Media Library**.
- **No TMDB or any licensed movie database.** Data comes only from:
  - the **YouTube Data API v3** (official, free quota);
  - the **Internet Archive** (archive.org public-domain feature films, free, no key).
- **Show everything by default.** The top of the page shows what is hot and popular now. Below it, a grid shows 3–4 rows first and loads more as the customer scrolls (infinite scroll).
- **Every customer can open, browse, search and save.** "Send to Studio" is allowed for every video, but only within the customer's own package. The workflow must be included, the video must fit the package's maximum length, and the customer needs enough minutes left. The page shows the reason when a video is not usable, and the server enforces the same rules.
- **Trending** defaults to a **worldwide mix** (several countries merged). The customer can switch to one country.
- Video descriptions stay in their **original language** (no AI translation).
- **archive.org links become a third New Project source**, next to Upload and YouTube, so a Free Classics video can be sent to Studio with one click.
- **Admin curation is part of Version 2:** channels and keywords per tab, Editor's Picks, hiding items, and API key and quota usage.
- The YouTube API key is added later by Admin in **Admin → Settings → API Keys & Models**. Until then, the page shows a friendly "not set up yet" state, and Free Classics still works.

မြန်မာအကျဉ်း — **Media Library** ဆိုတဲ့ customer menu အသစ်ပါ။ YouTube နဲ့ archive.org (copyright ကုန်ပြီးသား ရုပ်ရှင်ဟောင်း) ကနေ ရုပ်ရှင်၊ စီးရီး၊ Anime၊ ဘောလုံး၊ ဓမ္မ၊ Recap တွေကို ရှာ၊ ကြည့်၊ သိမ်းပြီး Studio ကို တစ်ချက်နှိပ်ပို့နိုင်ပါတယ်။ အပေါ်ဆုံးမှာ Hot / လူကြိုက်များတာ ပြမယ်၊ အောက်မှာ ၃–၄ row ပြပြီး scroll ဆွဲမှ ထပ်ဆွဲမယ်။ အားလုံး ကြည့်/သိမ်းလို့ရပြီး Studio ပို့ရာမှာ package (workflow၊ အရှည်၊ ကျန်မိနစ်) အတိုင်း ထိန်းမယ်။ TMDB မသုံးပါ။

## 2. Menu, route and frame

| Language | Sidebar group | Menu / page name | Subtitle |
|---|---|---|---|
| English | Workspace | **Media Library** | Find, save and send any source video to Studio. |
| Myanmar | အလုပ်နေရာ | **မီဒီယာ စာကြည့်တိုက်** | ဗီဒီယို source မှန်သမျှကို ရှာ၊ သိမ်း၊ Studio သို့ ပို့ပါ။ |
| Thai | พื้นที่ทำงาน | **คลังสื่อ** | ค้นหา บันทึก และส่งวิดีโอต้นฉบับไปยัง Studio |

- Sidebar order under Workspace: **Dashboard → Media Library → New Project**. Icon: a film-stack or "library" glyph in the existing outline icon style.
- Route: `/library` (Saved: `/library?tab=saved`; a video detail opens as a drawer over the page, URL `?video=<id>` so it can be shared or refreshed).
- Breadcrumb: **Workspace › Media Library** (plain text, small chevron, no pills).
- Keep the current customer AppLayout exactly:
  - sidebar (228 px expanded / 64 px collapsed, logo with "VERSION 2" underneath, storage/plan footer);
  - 56 px header (search trigger, language, theme, notifications, profile);
  - Dark and Light themes;
  - Myanmar / English / Thai.
- Dashboard → Quick Start gains one more tile: **Media Library**.

## 3. Visual contract

- Same premium Iris/Mint system: `AI_MEDIA_THEME_COLORS.md`, `resources/css/theme.css`. Use the real ZATLAN logo (`public/images/zatlan-3d-film-logo.png`).
- **Compact, borderless, raised cards.** Every clickable box (chips, tabs, cards, toggles) has **no border**. Each sits on a soft 3D shadow (`0 4px 10px #0004` + a 1 px top highlight). The selected state sinks into the Iris colour with an inner glow, exactly like the Studio "Choose what to create" cards. No decorative frames around text-only rows.
- Text 11–12 px, labels 10–11 px, page title 20–22 px; comfortable line height for Myanmar/Thai.
- Controls 36–40 px high on desktop; touch targets ≥ 44 px on mobile.
- Thumbnails are 16:9 with 12 px radius. Duration badge bottom-right; status badges top-left.
- States always use an icon + text, never colour alone.
- The page must not feel like YouTube. It is a calm, premium "creator's library": dark canvas, glowing poster art, generous gaps, few lines.

## 4. Page layout (desktop ≥ 1100 px)

From top to bottom:

1. **Page heading row:**
   - Library icon tile + **Media Library** + subtitle.
   - Right side: a **Saved** button with a count badge (opens the Saved tab) and a small "Powered by YouTube · Internet Archive" credit text.
2. **Big search bar** (full width, 44 px):
   - Placeholder "Search movies, series, football, Dhamma…".
   - Right inside the bar: a source chip (`All sources ▾` with YouTube / Free Classics) and the **Search** button.
   - Typing shows recent searches (stored per customer) under the bar.
3. **Category tabs** (one row of raised pills, scrollable on small screens):
   🔥 **Trending** · 🎬 **Movies** · 📺 **Series & Drama** · 🌸 **Anime** · ⚽ **Football** · 🙏 **Dhamma** · 🎞 **Best Recaps** · 🏛 **Free Classics** · 🔖 **Saved**
   The active tab sinks into Iris. Each tab may show a small dot when Admin added new Editor's Picks.
4. **Filter row** (one line, compact selects/chips; collapses into a "Filters" button with a bottom sheet on mobile):
   - **Country** 🌍: Worldwide (default) · Myanmar · Thailand · United States · United Kingdom · India · Japan · South Korea · China/HK/TW · Philippines · Indonesia · Vietnam. This filter shows on Trending, and as region/language on the search tabs.
   - **Length**: Any · Short (< 4 min) · Medium (4–20 min) · Long (> 20 min) · Full length (> 60 min, default on Movies).
   - **Uploaded**: Any time · Today · This week · This month · This year.
   - **Sort**: Relevance · Most viewed · Newest · Top rated (likes).
   - Tab-specific chips. Movies: genre keywords Action, Horror, Comedy, Romance, Thriller, Sci-Fi, Animation, Family, Thai, Korean, Chinese, Indian, Myanmar. Football: Premier League, La Liga, Champions League, Serie A, Bundesliga, Myanmar League. Dhamma: Admin's channel chips.
   - Toggles: **"Fits my plan"** (✅ only videos I can send now) and **"Free to reuse"** (🅒 Creative Commons + 🏛 public domain only).
   - A **Clear filters** icon button appears when any filter is on.
5. **🔥 Hot now carousel:**
   - A large horizontal row of 5–6 big cards (about 1.5× normal size), with arrow buttons and drag/swipe.
   - Rank badge **#1, #2…** with a flame icon.
   - Content: the current tab's top results by views (Trending tab: worldwide or selected country).
   - On Saved this area shows "Continue where you left off" instead.
6. **Editor's Picks strip** (only when Admin pinned items for this tab): a slim row with a ⭐ "Editor's Pick" label.
7. **Results grid:**
   - 4–5 columns on desktop, 3–4 rows first (12–16 cards).
   - When the customer scrolls near the bottom, the next 12–16 cards load automatically, shown first as skeleton cards (shimmer).
   - A small "Showing 32 results · Load more" row is the keyboard and screen-reader fallback.
   - At the end: "That's everything for this search" plus a "Search YouTube for more" link.
8. Footer credit: "Videos from YouTube. Free Classics from the Internet Archive (public domain)."

## 5. Video card

```
┌───────────────────────────────┐
│ [🔥#3] [🅒 CC]          [★ Save]│  ← badges top-left, save top-right
│        16:9 thumbnail          │
│                     [1:52:07]  │  ← duration bottom-right
└───────────────────────────────┘
 Title (2 lines max, ellipsis)
 Channel name · 1.2M views · 3 days ago
 [✅ Fits your plan]  or  [🔒 Needs 112 min · 12 left]  or  [✓ Already made]
```
- **Hover/focus** (desktop): the thumbnail lifts 2 px and shows a soft Iris glow. Two quick actions appear: **▶ Preview** and **➤ Send to Studio**.
- **Save** (bookmark) toggles instantly with a small pop animation and a toast "Saved to your library". A filled bookmark means saved.
- Badges (icon + text):
  - 🔥 #rank (hot)
  - 🅒 Creative Commons
  - 🏛 Public domain
  - ⭐ Editor's Pick
  - ✓ Already made (a project already uses this exact video link)
  - 🔖 Saved
  - ⏳ Live / Upcoming (not sendable)
- **Plan line** under the meta (always visible, small):
  - ✅ **Fits your plan** (mint);
  - 🔒 **Over your plan's 10-min limit** (amber);
  - 🔒 **Needs 45 min · 12 min left** (amber) with a **Buy minutes** link;
  - 🔒 **Movie Recap is not in your plan** (amber) with an **Upgrade** link.
  - The line is calculated for the customer's most likely workflow (Movie Recap for long videos, Shorts Maker for short ones). The send dialog shows the full picture for each workflow.
- Mobile: 2 columns. Hover actions become a single **⋯** button that opens a bottom sheet.

## 6. Video detail drawer

The drawer opens from the right (desktop, 520 px) or as a full-screen sheet (mobile) when a card is clicked.

- **Top:** an embedded YouTube player (official embed, 16:9) or an Internet Archive player for Free Classics. Under it:
  - the title (2 lines);
  - channel (with avatar);
  - views · likes · upload date · duration;
  - licence row: "Standard YouTube licence", "Creative Commons (CC BY) — credit the creator", or "Public domain — free to use".
- **Action bar (sticky):**
  - **★ Save**;
  - **➤ Send to Studio** (primary);
  - **↗ Open on YouTube / Archive**;
  - **⧉ Copy link**.
- **Description:** collapsible, original language, links shown as plain text.
- **Plan check card:** a mini table with one row per workflow, so the customer sees immediately what they can do:

| Workflow | Status |
|---|---|
| Summarize a Long Movie | ✅ Fits (uses 112 of 240 min) |
| Translate an Existing Recap | 🔒 Over 60-min limit |
| Subtitles | ✅ Fits |
| Shorts Maker | 🔒 Not in your plan — Upgrade |

- **"More like this":** a horizontal row of 6 related results (same tab and keywords).
- **Saved items only:** a **Status** selector (To do · In progress · Done) and a **Note** textarea (500 chars, autosave with a "Saved" tick).

## 7. Send to Studio dialog

The dialog opens when **Send to Studio** is pressed.

- Header: video thumbnail (small) + title + duration.
- Four workflow cards in a 2×2 grid, in the same style as Studio's "Choose what to create": **Summarize a Long Movie · Translate an Existing Recap · Subtitles · Shorts Maker**. Each card shows its plan status:
  - ✅ fits;
  - 🔒 with the reason;
  - hidden when the plan hides that workflow;
  - locked cards show the PRO / Paid badge, like Studio.
- Under the cards:
  - "This video is **1:52:07**. It will use about **113 minutes** of your **Movie Recap** minutes (**240** left)."
  - When it does not fit: an amber notice with **Buy minutes** or **Upgrade plan**, and the **Continue** button stays disabled.
- **Already made** warning (when the same link exists in a project): "You already made a project from this video — **Open project** or **Make another**".
- Footer:
  - **Cancel**;
  - **Continue to Studio** (primary). This creates the project, starts the import with the link, and opens Studio step 1 with the chosen workflow and the customer's default preset.
  - A toast: "Importing… you can keep browsing".
- The saved item (if any) moves to **In progress** automatically. It moves to **Done** when that project completes.

## 8. Saved tab

- Header row: **Saved** · count. Segmented filter: **All · To do · In progress · Done**. Sort: Recently saved · Title · Length.
- Same grid cards, plus:
  - a status pill on the thumbnail;
  - the note's first line under the title;
  - **Open project** for In progress / Done items.
- Bulk actions: tick cards to show a bottom action bar with **Mark as… · Remove from saved**.
- Empty state: an illustration of a bookmark with a film strip, the text "Save videos you want to work on — they will wait for you here.", and a **Browse Trending** button.

## 9. Free Classics tab (Internet Archive)

- Banner (slim, mint): 🏛 "**Public-domain films** — the copyright has expired, so you can recap, translate and publish them freely."
- Filters: Decade (1920s–1970s) · Genre (Comedy, Horror, Sci-Fi, Noir, Western, Animation, Silent) · Sort (Most downloaded · Newest added · Title).
- Cards show the 🏛 Public domain badge. Thumbnails come from the Archive. Durations are shown when known.
- Send to Studio uses the archive.org link (see §11).

## 10. States and messages

| State | What the customer sees |
|---|---|
| First load | Skeleton carousel (5 cards) + skeleton grid (12 cards), shimmer |
| Loading more | 4 skeleton cards at the end of the grid; the scroll position never jumps |
| No results | "Nothing found for “{query}”." + chips "Clear filters", "Try Worldwide", "Search YouTube" |
| YouTube not set up yet | Calm card: "Media Library is getting ready. Free Classics are available now." + **Open Free Classics** (other tabs show this card) |
| Daily search limit reached | Amber notice: "Today's new searches are used up. Showing saved results — new searches return tomorrow." Cached results still show |
| Network error | Inline card with **Retry**; already loaded cards stay |
| Video removed / private | The card dims with "No longer available" and offers **Remove from saved** |
| Live / upcoming video | ⏳ badge; Send is disabled: "Live streams can be used after they end" |
| Plan expired / no plan | Browsing and saving work; Send shows "Choose a plan to start" + **View Plans** |

## 11. New Project — archive.org source

- The New Project source tabs become: **Upload Video · YouTube Link · Archive.org**.
- The Archive.org tab works like YouTube Link: paste `https://archive.org/details/<id>`. A preview card shows the title, duration and 🏛 Public domain. Then **Import**, with the same progress (Checking → Downloading → Preparing).
- The plan check and minutes are the same as for YouTube.
- Error copy: "This Archive item has no playable video" / "This item is not public domain — choose another".

## 12. Admin side (Version 2)

**Admin → Settings → API Keys & Models** gains a **YouTube Data API** card:
- the key field (masked);
- **Test** (shows OK + remaining quota);
- daily quota bar ("6,400 / 10,000 units used today");
- a note "Free tier: 10,000 units/day. Searches are cached 24 h."

**New page: Admin → Settings → Media Library** (one compact page, tabs on top):
1. **Tabs & Keywords:** per tab (Movies, Series, Anime, Football, Dhamma, Best Recaps):
   - on/off switch;
   - search keywords (chips, add/remove);
   - default length;
   - default country;
   - drag to reorder the tabs.
2. **Channels:** add a YouTube channel by link (shows avatar, name, subscribers) and assign it to tabs (e.g. Dhamma, Best Recaps). Enable/disable; remove.
3. **Editor's Picks:** search or paste a video link → choose a tab → optional label ("New", "Must watch") → order by drag. Picks show first in their tab.
4. **Hidden:** videos or channels hidden from all customers, with the reason and who hid them; **Unhide**.
5. **Usage:** today's API units, cache hit rate, top searches this week, and most-sent videos.

All Admin changes are recorded in Audit & Security.

## 13. Behaviour rules (for implementation)

- **Quota-friendly design:**
  - Trending uses YouTube's most-popular chart (1 unit per country). The worldwide mix merges ~10 countries, removes duplicates and ranks by views.
  - Search results are cached 24 h per query and filter set.
  - Each tab's default list is pre-warmed nightly by a Scheduled Task.
  - Durations and statistics are fetched in batches of 50 (1 unit).
- **Infinite scroll:** 12–16 per page using YouTube page tokens / Archive pages. Stop after about 300 results per query.
- **Plan checks:**
  - The page shows them for guidance.
  - **The server repeats them** when the project is created: workflow access, maximum video length, minutes left (including top-ups) and storage.
  - The customer cannot bypass them from the browser.
- **Already made:** matched by video ID against the customer's own projects.
- **Saved items** belong to the customer and are never shared. Removing a saved item does not touch projects.
- **Rate limits:** a customer may run about 20 new searches per minute. Cached results are not limited.
- **Licence:** YouTube results keep their licence field (standard / creativeCommon). Archive items must be public domain to show in Free Classics.
- Keyboard:
  - `/` focuses search;
  - arrow keys move inside the carousel;
  - `S` saves the focused card;
  - `Enter` opens the drawer;
  - `Esc` closes it.

## 14. Images to generate

1. Desktop, Dark, **Trending** (Worldwide): heading, search, tabs, filters, Hot carousel, grid with mixed plan badges.
2. Desktop, Light, **Movies** tab with the "Full length" filter, the Action genre chip and one card hovered.
3. Desktop, Dark, **video detail drawer** open: player, plan-check table, More like this.
4. Desktop, Dark, **Send to Studio dialog**: Movie Recap ✅, Shorts 🔒 Upgrade, minutes summary.
5. Desktop, Dark, **Saved** tab: status filter, notes, bulk action bar.
6. Desktop, Dark, **Free Classics** tab with the public-domain banner.
7. Mobile, Dark, Trending: 2-column grid, scrollable tabs, Filters button.
8. Mobile, Dark, the drawer as a full-screen sheet with a sticky action bar.
9. Admin, Dark, **Settings → Media Library** (Tabs & Keywords and Editor's Picks).
10. Empty and limit states: no results, YouTube not set up yet, daily limit reached.
