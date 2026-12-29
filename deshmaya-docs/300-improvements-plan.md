# Desh Maya Dashboard — 300 Improvements Plan

Date: 30 Dec 2026. Local commit V24–V103, push na (Fahad approval dile push).
**Total: 298/300 done — OM 100/100, Sales 100/100, BD 98/100. Baki 2: BD81 company name decision, BD85 social enquiry connect.**
A-Z recheck abar 30 Dec 03:28 Dhaka run (V103, Quality & Export dashboard shoho): real bug fix — Quality hold delivered/shipped shipment eo boshto (status noshto), note stamp jog hote hote 500-char column overflow crash hoto, purono held shipment 20 delivered er niche hariye jeto; ekhon hold shudhu planned/packing, note cap + audit log, active-first list, button e aria-label. Quality panel visit website visit count e dhuke BD te dekhato, inbox theke colleague tap korle 403 dead-end, menu te 'Market' link Home e jeto — 3 tai fix. OM panel share kora onno role (Content/Creative/Social/Accounts/Viewer) OM er name/photo nijer header e dekhto, dead Employees/Settings link, Overview te global count/intake/timeline + onner current task title + Create task button dekhto — ekhon manager-only, nijer task sudhu. Draft payslip net Overview/Salary page e staff final mone korto — hide (MyPayslip rule). Task due time 6 ghonta age (UTC) dekhato ar edit e protibar aro 6 ghonta sore jeto (MyTasks/TaskBoard/WorkIntake/Overview/RoleOverview/Sales calendar) — ekhon Dhaka. BD task due 23:59 UTC save hoto (porer din sokal Dhaka), overdue follow-up unchanged rekhe owner assign kora jeto na, buyer-type filter e dead 'Hidden' option — fix. Sales shipment BD-field (product_name/destination/arrival_date) hole faka dekhato — fallback. Month default UTC (payroll/export/overview), audit date filter UTC, inbox unread badge filter e bodle jeto, Approvals/WorkIntake/TaskBoard non-manager snapshot leak, money float format e cent hariye jeto, System Health e hardcoded green deploy check, TaskBoard 300 cap e approved task open kaj lukiye dito — sob fix. Admin-only login operations panel e dhukte pare na eta existing test diye lock kora ache, bodlano hoy nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
V56: live origin/main local branch e merge hoise (75 conflict e local dashboard rakha, live theke sudhu performance index migration newa). Ekhon push fast-forward hobe, Fahad approval baki. A-Z recheck 28 Dec 15:28 Dhaka: OM 26 page, staff 5 page, 30 blade view (24 operations + 5 staff + 1 admin widget), 86 form — 77 POST form e CSRF ache, 9 GET/other, button type sob ache, checkbox sob label er vitore, img alt ache, JS syntax ok (app.js + presence.js), TODO/dd/dump nai. Repo clean, local origin/main ref theke 135 commit ahead (V59 porjonto); ei run e push kora hoyni, Fahad approval chara push hobe na.
A-Z recheck abar 28 Dec 18:46 Dhaka (V59): OM 26 page class, staff 5 page class, dashboard 29 blade view, 86 form — 77 POST form er sobgulote CSRF, 95 button sob type ache, 3 img sob alt ache, duplicate id nai, dashboard blade er 53 route name sob routes file e defined, target=_blank sob rel ache, input aria-label ache (datetime/month/range e maxlength lage na), JS syntax ok (app.js + presence.js), CSS brace balanced (command + app), TODO/dd/dump nai. BD81 company name hidden + note ache, BD85 "Social enquiry not connected" honest note ache, fake count nai. PHP runtime local nai, test CI te push er somoy cholbe. Baki 2 point Fahad decision/connect chara hobe na.
A-Z recheck abar 28 Dec 19:13 Dhaka run (V60): route name 89, duplicate nai; route()/view()/x-component/wire method/asset/dead href# check ok (false alarm gula guarded); blade directive balance ok, shipments duplicate create hasTable guard e safe, dashboard e unescaped {!! !!} nai, JS node --check ok, 198 input er sob label/aria ache. Notun choto fix: 14 number + 4 link input e mobile inputmode (taka decimal, minute/target numeric, link url) — OM/Sales/BD 12 file, test add. Eta 300 list er baire extra, count 298/300 e thaklo. Push na, Fahad approval baki.
A-Z recheck abar 28 Dec 19:58 Dhaka run (V61): confirm dialog 16, input 128 (select 52, textarea 18, button 95, form 86, table 17). Real bug fix: payment/salary/employee confirm e name/party/month sorasori JS string e boshto — apostrophe thakle confirm bhenge form confirm charai submit hote parto; ekhon @js diye safe. Sathe phone input type=tel+autocomplete, inbox+Sales search type=search, 4 link input + employee code + payment reference e autocorrect/spellcheck off. Test add. Eta 300 list er baire extra, count 298/300 e thaklo. Push na, Fahad approval baki.
A-Z recheck abar 28 Dec 20:43 Dhaka run (V62): real gap — double-tap/slow net e POST form (payment/salary/broadcast/task) duplicate submit hote parto, guard chilo na. Ekhon 3 dashboard ei double-submit lock (confirm cancel hole lock na, clicked button er value nosto na, 10s/back page e unlock) + 3 photo loading=lazy. Test add. Eta 300 list er baire extra, count 298/300 e thaklo. Push na, Fahad approval baki.
A-Z recheck abar 28 Dec 21:28 Dhaka run (V63): real gap — 50 success/error flash message (20 file, 3 dashboard) e role chilo na, screen reader kaj hoise kina announce korto na (BD + attendance approval e chilo, baki te na). Ekhon success role=status, error role=alert, import error/note shoho. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 3 img lazy+alt, JS node --check ok, CSS brace balanced, TODO/dd/dump nai (add( false alarm). Test add. Eta 300 list er baire extra, count 298/300 e thaklo. Push na, Fahad approval baki.
A-Z recheck abar 28 Dec 22:13 Dhaka run (V64): real gap — task progress bar sudhu width/colour diye bujha jeto, percent number chilo na OM Overview team card + Task Board e; Sales/BD home e nijer task progress dekhai jeto na (data teo chilo na); BD country target e actual/target chilo, percent chilo na. Ekhon 4 jaygay dm-progress bar e role=progressbar + aria value, Overview/Task Board/Sales-BD home e "Progress X%" text, BD target e percent text. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img lazy+alt, JS node --check ok, CSS brace balanced, TODO/dd/dump nai (add( false alarm). Test add. Eta 300 list er baire extra, count 298/300 e thaklo. Push na, Fahad approval baki.
A-Z recheck abar 28 Dec 22:58 Dhaka run (V65): real gap — Action Centre filter chip selected kina sudhu colour diye bujha jeto (aria-current chilo na, BD market e chilo), 7 GET filter form er label chilo na (Sales search role=search + BD market label agei chilo), Audit/Sales Prev-Next link e kon page e jabe bola chilo na. Ekhon chip e aria-current, 9 GET form ei label/search role, pagination e rel=prev/next + "page X of Y" label. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img, JS node --check ok, CSS brace balanced, TODO/dd/dump nai. Test add. Eta 300 list er baire extra, count 298/300 e thaklo. Push na, Fahad approval baki.
A-Z recheck abar 28 Dec 23:43 Dhaka run (V66): real gap — 10 new-tab link (website/proof/asset/inbox file/BD Map/Sales WhatsApp) e screen reader bujhto na notun tab khulbe, ar "Open/Map/WhatsApp" repeated link konta kar bujha jeto na. Ekhon protita te context soho aria-label "(opens in new tab)" — OM 6 file, Sales company name, BD country name. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img lazy+alt, 10/10 new-tab link labelled, JS node --check ok (app.js + presence.js), CSS brace balanced, TODO/dd/dump nai. Test add. Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 00:28 Dhaka run (V67): real bug — menu sheet script er pore print hoy, tai Bangla/English toggle er click handler kokhono lagto na (button tokhono parse hoy nai), saved Bangla label menu te asto na; ekhon DOM ready hole wire hoy. Sathe shared chrome (3 dashboard): notification button e unread count label (badge bodlale label o bodlay), 3 toggle e aria-controls, pop/sheet/FAB e region label, notification Read/Working button e title context, dark mode aria-pressed. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img, inline chrome JS + app.js + presence.js node --check ok, CSS brace balanced, TODO/dd/dump nai. Test add. Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 01:13 Dhaka run (V68): real gap — 16 dashboard table (OM 12 page, Sales/BD card view) e caption chilo na, screen reader table ta kisher bujhto na; per-row Assign/Correct/Edit summary konta kar bola chilo na. Ekhon 16/16 table e sr-only caption, Assign e item title, Correct e person name, Edit e task title/message context. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img, JS node --check ok (app.js + presence.js), CSS brace balanced, TODO/dd/dump nai (add( false alarm). Test add. Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 01:58 Dhaka run (V69): real gap — inbox people-strip e presence sudhu colour dot chilo (button label e chilo na), unread pill sudhu number (Inbox + Overview), open chat sudhu colour diye bujha jeto, participant dot er title screen reader pore na. Ekhon button label e presence, pill e sr-only "N unread", open row te aria-current, participant name+presence sr-only, decorative dot (Inbox/Overview/Employees) aria-hidden. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, JS node --check ok (app.js + presence.js), CSS brace balanced, TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add. Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 02:48 Dhaka run (V70): real gap — leave/export/BD market date range ar attendance correction check-in/out e "to" date "from" er age diye submit hole server error ba faka result asto, client e badha chilo na. Ekhon shared script (3 dashboard) same form er pair e min/max link kore (from_date/to_date, from/to, check_in_at/check_out_at — check-out ontoto check-in+1 minute), user er value bodlay na, ulta hole browser submit er somoy bole; server validation ager motoi. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img, JS node --check ok (app.js + presence.js) + range logic node stub e verify, CSS brace balanced, TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add. Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 03:28 Dhaka run (V71): real gap — 4 file input (CSV import, inbox attach, voice, photo proof) e server limit label e chilo na, boro file/ba 5 er beshi file submit hole server reject korto, user bujhto na keno. Ekhon protita input e server er limit (CSV 2 MB, inbox/voice 5 file protita 10 MB, photo proof 5 MB) label + data attribute e, shared script select er somoyei check kore short message diye input clear kore; server validation ager motoi. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, 4/4 file input e limit, JS node --check ok + size logic verify, CSS brace balanced (881/881), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 04:13 Dhaka run (V72): real gap — protita page e h1 er por section title h3 chilo, h2 chilo na, sub-heading h4 — screen reader heading list e level skip hoto (3 dashboard ei, 29 page). Ekhon section title h2 (83), sub-heading h3 (22), h4 nai; CSS selector o bodlano, size/colour ager tai, look bodlay nai (dead 17px h2 rule remove, na hole section title boro hoye jeto). Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt+lazy shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok, CSS brace balanced (879/879), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 04:58 Dhaka run (V73): real gap — notification/menu/FAB popover ekshathe khule overlap korto (ekta khulle baki bondho hoto na, aria-expanded purono button e true theke jeto), Esc dile focus hariye jeto, closeAll Filament er sob aria-expanded reset korto, ar sob notification read hole faka jayga + "Mark all read" button theke jeto (empty text asto na). Ekhon ekta khulle baki 2 bondho + aria sync (sudhu nijer 3 toggle), Esc e focus toggle button e fire, badge 0 + visible row na thakle "No new notification" dekhay ar mark-all/hint lukay. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, duplicate id nai, inline chrome JS + app.js + presence.js node --check ok + dmToggle logic node stub e verify, CSS brace balanced (879/879), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 05:43 Dhaka run (V74): real bug — Sales/BD footer Tasks link home#dm-tasks, tai pathname-only match e Home + Tasks duitai current (green) dekhaito; ekhon hash miliye sudhu ekta current, hash bodlale (Tasks tap) update hoy. Sathe notification swipe: vertical scroll eo row side e sore jeto, touchcancel hole row sore thaka obosthay atke thakto — ekhon horizontal beshi holei swipe/read-working, cancel e reset. Bangla mode e footer/menu text Bangla holeo aria-label English thakto — ekhon label o language onujayi (Tasks = "আমার কাজ"). Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt+lazy shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, inline chrome JS + app.js + presence.js node --check ok + footer/swipe logic node stub e verify (home e sudhu Home, #dm-tasks e sudhu Tasks, vertical scroll e swipe na), CSS brace balanced (879/879), TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 06:28 Dhaka run (V75): real gap — per-row button/link (Sales Email/Call, Inbox Pin/Edit/Delete/Make task, My Tasks + Sales/BD home Accept/Start/Blocked/Submit, Approvals Approve/Reject, Advances/Employees/Task Board Save, BD enquiry Save + partner/note/target Delete, Sales reminder Delete) screen reader button list e sob ek rokom shunaito, konta kar bujha jeto na (WhatsApp e company label chilo, Email/Call e chilo na). Ekhon protita te context label — company / sender+time / task title / approval title / person / partner / note / target; BD enquiry label e company/contact nai (BD81 hidden rule), product+country+time sudhu. Sathe Bangla mode e footer/menu label Bangla holeo lang attribute chilo na, screen reader English pronunciation e porto — ekhon label er nijer lang bn/en set hoy, puro page er lang bodlay na. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt+lazy shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, repeated no-label button sudhu Filter (3 page e ekta kore), JS node --check ok (app.js + presence.js) + applyLang lang logic node stub e verify (bn mode e lang=bn, en mode e lang=en), CSS brace balanced (879/879), TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 07:13 Dhaka run (V76): real gap — V75 er por baki per-row control (payment Apply/password/action, payslip adjust/hold, payroll approve/release, daily update approve/correction, quality score/decision, announcement unpin/open thread, progress slider + Save progress, task-board/intake edit field, attendance correction field, Sales status chip/owner/note/amount, stock save, BD enquiry assign/follow-up/buyer-type, Action Centre/Overview action link, 4 progressbar) screen reader list e generic shunaito, konta kar bujha jeto na — money row te eta risky. Ekhon 15 file e 65 control e context label — party+amount / person+month / task title / company / product+country+time (BD te company/contact nai, BD81 rule). Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt+lazy shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, generic "Task progress" label 0, presence.js node --check ok, CSS brace balanced (879/879), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 07:58 Dhaka run (V77): real safety gap — task asset/proof link browser e type=url chilo, kintu server asset_url/proof_url sudhu string nito; direct POST e javascript:/data: link save hoye My Tasks/Quality/SOP page e clickable hote parto. Ekhon server sudhu http/https link nebe (intake assign, direct task, task transition, Sales/BD proof submit), TaskService o unsafe link bad dey, ar purono unsafe stored value My Tasks/Quality/SOP e link hisebe dekhabe na. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok (app.js + presence.js), CSS brace balanced (command 879/879, app 1143/1143), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 09:28 Dhaka run (V78): real safety gap — BD Market CSV browser e bane, quote escape chilo kintu formula guard chilo na; public enquiry theke asha product/country =, +, -, @ diye shuru hole Excel/Sheets e formula hisebe cholte parto (server CSV te csvSafe/CsvValue guard agei chilo, ei client CSV te chilo na). Ekhon esc() formula-starter cell er age single quote bosay, normal cell ager motoi. Check: 29 dashboard blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok (app.js + presence.js) + esc logic node e verify (=,+,-,@,space-= neutralized, normal/quote/null thik), CSS brace balanced (command 879/879), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 10:13 Dhaka run (V79): real bug — Excel/Sheets theke save kora CSV te UTF-8 BOM thake, import e trim BOM soray na bole prothom header mile na, "Missing column(s): name" error diye import atke jeto; ulta dike export/template/BD market CSV te BOM chilo na bole Windows Excel Bangla naam/note garbled dekhaito. Ekhon import BOM bad dey, server export + template + BD client CSV BOM shoho jay (BD te charset=utf-8 o). Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt+lazy shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok (app.js + presence.js), CSS brace balanced (879/879), TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 10:58 Dhaka run (V80): real gap — server e conditional required client e thik moto chilo na, tai faka submit server error diye fire asto. Payments e onchange chilo, kintu prothom action release/refund hole (approved/released row) password initially required chilo na; Advance adjust default holeo amount required chilo na (cancel e lage na); Employee role bodlale reason + password lage, client e seta bola chilo na (role na bodlale designation edit e lage na). Ekhon initial state + change duitai server rule er sathe mile, role select e person name label o ache. Check: 29 dashboard blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok + toggle logic node e verify (approved/released password required, pending/held na; adjust amount required, cancel na; role bodlale reason+password required, na bodlale na), CSS brace balanced (command 879/879, app 1143/1143), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 11:43 Dhaka run (V82): real gap — file picker image/*, audio/* bolto, kintu server sudhu nirdishto type ney; iPhone HEIC photo, FLAC voice, SVG inbox e pick kore submit hole server reject korto, user bujhto na keno. Ekhon 4/4 file input (inbox attach + voice — 3 dashboard ei shared, Sales/BD photo proof, CSV import) picker accept + client extension check server er exact list er sathe mile, vul type select er somoyei short message diye clear hoy; voice recorder er mp4/ogg/webm allowed list ei ache. Check: 29 dashboard blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok + extension logic node e verify (HEIC/FLAC/SVG/no-ext bad, JPG/WebM/XLSX/ZIP ok), CSS brace balanced (889/889), TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 12:28 Dhaka run (V83): real gap — taka column decimal(12,2), kintu server money rule e max chilo na; extra zero diye 10000000000 likhle validation pass kore database overflow error asto, clear message asto na (Sales quote amount e cap agei chilo, OM money te chilo na). Ekhon OM money 8 field + approval amount e max 9999999999.99, ar 10 money number input e browser max o ache — sob 14 number input ei ekhon max ache. Check: 29 dashboard blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok (app.js + presence.js), CSS brace balanced (889/889), TODO/dd/dump nai (add( false alarm). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 13:13 Dhaka run (V84): real gap — dashboard search e % ar _ LIKE wildcard hishebe kaj korto, tai Inbox/Sales Quotes/Audit Log e sudhu "%" likhle sob row match hoto, "_" jekono character match korto; sathe Inbox search + Audit action filter e server cap chilo na (blade maxlength 80 sudhu, Sales/BD te cap agei chilo), lomba crafted URL query te jeto. Ekhon shared LikeSearch helper %/_/! literal kore (MySQL+SQLite duita tei same escape), 3 dashboard er search ei (Inbox title/body, Sales 5 column, Audit action), Inbox q + Audit action server e 80 cap + trim, Inbox unknown type filter all e fire jay. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, duplicate id nai, JS node --check ok (presence.js), CSS brace balanced (command 889/889, app 1144/1144), TODO/dd/dump nai (add( false alarm), LIKE escape logic sqlite e verify. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 13:58 Dhaka run (V85): real gap — crafted link e array query param (?q[]=x, ?type[]=y, ?page[]=2) dile (string) cast "Array to string conversion" diye page 500 hoto, 3 dashboard er 9 page ei (OM Inbox/Audit/Action Centre/Reports/Attendance/Assign Board/Dashboard Options, Sales Quotes, BD Market). Ekhon shared QueryParam helper string/int duitai safe — array ba ulta-palta value default e fire jay, page normal khule; int e 18 digit cap, overflow na. Sathe BD Market custom range e 2020-02-31 type impossible date createFromFormat e 2 March hoye silently filter bodle dito — ekhon checkdate, invalid hole default range. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok (app.js + presence.js), CSS brace balanced (command 889/889, app 1144/1144), TODO/dd/dump nai, raw (string)/(int) query cast 0. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 14:43 Dhaka run (V86): real gap — CSV import dry-run pass kore confirm e giye fail/rollover hoto. Attendance date sudhu format check chilo, 2026-02-31 dry-run pass korto; check_in/out 99:99 o pattern e milto, Carbon din par kore roll kore worked minute vul hoto. Employee name/code/designation/phone ar task title 255+ character hole dry-run ok, confirm e database error. employee_code onno karo ba ek file e dui joner hole unique index e confirm majhkhane SQL error, dry-run e dhora porto na. Task due_at 2026-02-31 strtotime e 3 March hoye jeto. Ekhon dry-run ei sob dhora pore clear message e: checkdate, time 00:00-23:59, 255 limit, duplicate code (file er vitore + database, nijer code thik ache, skipped row code block kore na). Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, h1 29/h2 83/h3 22/h4 0, duplicate id nai, JS node --check ok (app.js + presence.js), CSS brace balanced (command 889/889, app 1144/1144), TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 15:28 Dhaka run (V87): real gap — dashboard form er 19 date/datetime field e plain `date` rule chilo, jeta strtotime diye pore; tai 2026-02-31 silently 3 March hoye jeto ar "tomorrow"/"next friday" type lekha o accept hoto (leave/overtime, daily update, attendance correction, salary effective/payment due, task due x4, inbox task due, Sales follow-up/ETA/reminder, BD event/follow-up/task due — 3 dashboard ei). Ekhon shared DateInput helper: date field sudhu real Y-m-d (checkdate), datetime field sudhu real Y-m-dTH:i(:s) real clock time shoho, baki reject clear message e. Check: 30 blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, h1 29/h2 83/h3 22/h4 0, JS node --check ok (app.js + presence.js), CSS brace balanced (app 1144/1144), TODO/dd/dump nai, plain date rule 0 baki. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 16:13 Dhaka run (V88): real gap — array input e cap chilo na: approval payload nested/hajar-key array DB te save hoto, QA checklist unlimited item, broadcast user_ids unlimited, sidebar option unlimited — crafted POST e DB bloat + slow page. Sathe task checklist label 255 char er beshi hole DB column error dito, ar 150 line checklist mane 150 row. Ekhon payload max 50 key + sudhu choto scalar value (nested reject), QA checklist max 100 item protita max 255, broadcast max 500 jon, sidebar max 20 group/50 item, task checklist prothom 100 item + label 255 char e kata (crash na) — 3 dashboard ei shared. Check: 30 blade, 86 form, JS node --check ok (presence.js), TODO/dd/dump nai, array rule sob cap shoho 0 baki. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 16:58 Dhaka run (V89): real gap — OM export e ulta date range (from > to) silently faka CSV dito, mone hoto data nai; ekhon clear error, sudhu to dile ba thik range dile ager motoi chole. Sathe public page guard: blog ?category[]=x array where() te giye 500 dito, quote ?product[]=x o guard holo; product search e %/_ wildcard sob match korto ar lomba search cap chilo na — ekhon LikeSearch literal + 100 cap. Money/employee password field e length cap chilo na, ekhon max 1024. Check: target=_blank sob rel ache, img sob alt ache, button sob type ache. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 17:43 Dhaka run (V90): real gap — inactive / non-staff ke task ba quote assign kora jeto (picker e na thakleo stale page theke submit), kaj hariye jeto karon se login korte pare na; Sales quick task e guard chilo, OM assign/reassign, BD task, Sales/BD quote owner e chilo na. Ekhon TaskService central guard (OM intake/direct/reassign, Sales quick, inbox convert) + BD task + Sales/BD quote owner — sudhu active staff. Sathe BD contact guard sudhu body/contact_note e chilo, title/name/country te phone/email rakha jeto — ekhon sob free-text field e; ar date (2026-12-29) / year range ke phone mone kore reject korto, ekhon date bad diye check, fair title e date thakle save hoy. Check: 29 dashboard blade, 86 form, 77 POST = 77 CSRF, 95 button sob type ache, 3 img alt shoho, JS node --check ok, TODO/dd/dump nai, contact regex node e verify (phone/email reject, date/year-range pass). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add 2 file e (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 18:28 Dhaka run (V91): real money gap — ekjon staff overlap leave ba ek din e duplicate overtime submit korte parto (stale page/resubmit); duitai approve hole payroll unpaid leave din duibar kete nito ar overtime minute jog hoye double taka dito. Ekhon ApprovalService central guard: pending/approved overlap leave + same-day overtime reject clear message e, rejected hole abar chaite pare, onno manush/non-overlap date ager motoi chole — 3 dashboard er shared leave/overtime form ei kaj kore. Check: 29 dashboard blade, 86 form, 77 POST = 77 CSRF, 95 button, 3 img, JS node --check ok (app.js + presence.js), TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 19:17 Dhaka run (V92): 5 real guard gap — (1) released payroll run abar approve kore status namiye abar release kora jeto, salary advance duibar kata jeto; ekhon released run approve badha, ar held payslip o released run e adjust badha (released month total bodlabe na). (2) Draft daily update (submit e hoy nai) OM approve korte parto, half lekha lock hoye staff ar edit/submit parto na; ekhon draft review badha, submit hole chole. (3) Approved/cancelled closed task assignee nije abar in_progress kore khulte parto, quality/completed date ulta-palta hoto; ekhon closed task move badha. (4) Sales greeting reminder double submit e duibar save hoto; ekhon same manush+name+date+type (case/space alada holeo) duplicate badha. (5) BD target e "United Kingdom" ar " united  kingdom " alada row hoto, target split hoto; ekhon space trim + case-insensitive khuje ek-i row update. Test add 3 file e (OM/Sales/BD; PHP local nai, CI te cholbe, syntax manual check). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 20:43 Dhaka run (V93): 5 real guard gap — (1) OM attendance correction e sudhu check-out bodle existing check-in er age dile ulta time save hoto, worked 0 holeo shift-end theke overtime jog hoto; ekhon merged time check + ulta time e overtime 0. (2) Future work_date e correction dile future present row banto, payroll month e dhukte parto; ekhon badha. (3) Sales shipment double submit e duibar save hoto; ekhon same product+country+status+ETA (case/space alada holeo) duplicate badha, onno ETA chole. (4) Sales price note double submit e duibar; ekhon same manush+product+note duplicate badha. (5) BD partner + note double submit e duibar save hoto, list/status split hoto; ekhon partner name+country ar note type+title+event date duplicate badha, onno country/date chole. Test add 3 file e (OM/Sales/BD; PHP local nai, CI te cholbe, syntax manual check). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 21:28 Dhaka run (V94): 6 real guard gap — (1) OM generic approval form diye type=leave/overtime + payload e onno karo record id bosiye tar leave/overtime hijack hoto; ekhon generic form e leave/overtime badha (nijer form ache), ar sync e record er malik = requester na hole sync hobe na. (2) Assigned/done intake theke abar task banto (stale page/double submit); ekhon transaction er vitore lock diye sudhu new/organised intake assign hobe. (3) Closed quote Sales owner/note/status bodle abar khulte parto; ekhon Sales er jonno locked, OM/admin parbe. (4) System message (task assigned/status line) sender nije edit/delete kore history falsify korte parto; ekhon service level e sob caller er jonno badha. (5) Deactivated BD purono session theke direct POST e write korte parto; ekhon guard e inactive badha (is_active null hole badha na). (6) BD onno jon er target overwrite korte parto (audit e age/porer number o chilo na), closed enquiry bodlate parto, ar field na pathale assigned_to/follow_up null hoye jeto; ekhon target owner/OM sudhu + audit before/after target_enquiries, closed enquiry BD er jonno locked (OM/admin parbe), absent field e ager value thake, empty string e clear hoy. Check: sob blade 82 POST form = 82 CSRF, TODO/dd/dump nai, JS change nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add 3 file e (OM/Sales/BD; PHP local nai, CI te cholbe, syntax manual check). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 21:30 Dhaka run (V95): real safety gap — deactivated account panel e dhukte pare na, kintu purono session theke direct POST/GET e OM payroll/export, Sales quote assign/status/target, attendance, daily update, presence sob hoto (V94 e sudhu BD guard chilo). Ekhon shared EnsureActiveAccount middleware puro dashboard auth group e (67 route, 3 dashboard) — inactive hole 403 short message "Your account is inactive. Ask OM." (JSON eo same), is_active null (purono row) hole badha na, BD guard o defense hisebe ache. Check: JS node --check ok (app.js + presence.js), changed PHP brace/paren delta balanced, TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add OM + Sales file e, BD V94 expectation 403 e update (PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 22:18 Dhaka run (V96): 7 real guard gap — (1) OM salary structure e field na pathale (stale/partial form) allowances/overtime/deductions/mode 0/null hoye jeto, inactive structure nije active hoye jeto; ekhon absent field e ager value thake, explicit 0/null e clear/set hoy. (2) Duplicate employee_code dile clear error er bodle 500 crash hoto (DB unique, validation chilo na); ekhon unique validation (nijer code abar save chole). (3) Dashboard options e sidebar field na pathale sob menu group hidden hoye jeto; ekhon absent mane no change, clear message. (4) QA review cholakale assignee nije task move kore review bypass korte parto, ar closed task reassign kore approved kaj onno jon er name e jeto; ekhon QA te sudhu OM move, closed task reassign badha. (5) Inbox message double submit e ek-i message theke 2 task banto; ekhon convert ekbar-i hobe. (6) Sales quote e assigned_to field na pathale owner clear, note/amount/follow-up null hoye jeto; ekhon absent e ager value thake, empty te clear hoy, currency empty hole ager tai. (7) BD contact guard dot/parenthesis phone (01712.345.678, (017) 1234-5678) dhorte parto na; ekhon reject, price/date note pass (regex node e verify). Check: 82 POST form = 82 CSRF, 102 button sob type ache, 14 img alt shoho, JS node --check ok (app.js + presence.js), TODO/dd/dump nai, changed PHP brace/paren delta balanced. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add 3 file e (OM/Sales/BD; PHP local nai, CI te cholbe, syntax manual check). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 23:19 Dhaka run (V97): 10 real guard gap — (1) OM draft payroll approve charai release hoto, approved run regenerate/adjust korle approved status thekei number bodle jeto, released run er held payslip unhold hole taka atke jeto; ekhon release sudhu approved, regenerate/adjust mane abar draft+approve, released run e hold/unhold badha, page e draft e "Approve first". (2) Conversation attachment access check er age public disk e save hoto (non-participant orphan file), broadcast pawa keu OM announcement unpin korte parto, OM direct 1:1 message edit/delete/task-convert korte parto; ekhon access age, fail hole file delete, pin sudhu sender/OM, edit/delete/convert e access lagbei. (3) Employee is_active empty pathale deactivate hoye jeto, sesh OM nije demote kore dashboard OM-shunno korte parto; ekhon null mane no change, sesh active OM demote/deactivate badha. (4) CSV import existing employee role password/reason charai bodle dito, 1000 row er porer gula chupchap bad jeto, whitespace cell e midnight check-in/faka status hoto; ekhon role import e bodlabe na (note shoho), 1000+ row clear error, cell trim ekbare. (5) Sales quote owner BD/Content ke deya jeto (tara Sales page khulte pare na, quote atke jeto); ekhon owner sudhu Sales/OM/admin, list eo tai. (6) Amount chara sudhu currency pathale BDT amount USD hoye jeto, amount 0 page e dekhai jeto na; ekhon currency amount er sathei, 0.00 dekhay. (7) Sales/BD quick task double submit e duibar banto; ekhon open same task thakle badha, done hole abar deya jabe. (8) Greeting past date save hoye "Due soon" e atke thakto, price note duplicate guard chirodiner chilo ar onno Sales dile duplicate hoto; ekhon past date badha, price note sesh 24 ghonta jekono Sales. (9) BD contact guard Bangla digit/slash/underscore phone ar space deya email dhorte parto na, note duplicate e country alada holeo reject hoto; ekhon sob badha, slash date/price pass, country alada hole note save hobe. (10) Buyer country/product field e email/phone likhle BD page+CSV te beriye jeto, follow-up due today "overdue" dekhaito, role-less user task select e asto; ekhon contact moto hole "Hidden", due today overdue na, Dhaka month/calendar, people list e staff/admin sudhu. Check: 82 POST form = 82 CSRF, JS node --check ok (app.js + presence.js), TODO/dd/dump nai, changed PHP brace/paren delta balanced, contact regex case verify (Bangla/slash/underscore/spaced email badha, slash date/price pass). BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add 3 file e (OM/Sales/BD; PHP local nai, CI te cholbe, syntax manual check). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 29 Dec 23:49 Dhaka run (V98): 9 real guard gap — (1) OM non-admin owner/admin account deactivate kore recovery lock-out korte parto; ekhon admin deactivate sudhu admin. (2) Submitted/QA review cholakale assignee checklist tick/untick kore reviewer er evidence bodle dito; ekhon review e sudhu OM. (3) Approved daily update stale page theke needs_correction hoto, needs_correction resubmit charai approve hoto; ekhon review sudhu submitted theke. (4) Sales quote e amount='' clear pathaleo currency bodle jeto, pore amount-only save e purono number notun currency te boshto; ekhon real amount thaklei currency bodlabe. (5) Proof photo te SVG (script shoho) public disk e jeto, OM proof link khulle site origin e cholto, submit fail hole orphan file thakto; ekhon raster mimes sudhu (picker eo SVG nai), fail hole file delete. (6) Past greeting 100 ta / delivered shipment 50 ta hole due greeting ar active shipment list theke hariye jeto; ekhon upcoming greeting age, active shipment age. (7) BD New market suggestion e buyer country mask chara beroto (phone/email); ekhon maskContact. (8) Comma phone (01712,345,678) ar Eastern Arabic digit phone guard/mask bypass korto; ekhon badha, comma price (1,250,000) pass (regex node e verify). (9) BD custom range e vs-before prev window 1 din kom hoto, delta boro dekhato; ekhon inclusive din soman window. Check: JS node --check ok (app.js + presence.js), changed PHP brace/paren delta balanced, TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add 3 file e (OM/Sales/BD, V82 picker expectation update; PHP local nai, CI te cholbe, syntax manual check). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 30 Dec 00:28 Dhaka run (V99): 11 real guard gap — (1) OM payroll regenerate e Adjust bonus/deduction (payslip-linked) chupchap hariye jeto; ekhon abar jog hoy, future month payroll generate o badha. (2) Submitted task assignee nije in_progress kore review queue theke tule proof bodlate parto, progress payload e 0% o hoto; ekhon submitted sudhu OM, progress 100 lock. (3) Overview money total blade e hide thakleo Livewire snapshot e staff er browser e jeto; ekhon manager na hole total server ei bane na. (4) Sales WhatsApp: UK number 07700... BD 880 baniye stranger er kache price reply jete parto; ekhon sudhu strict BD mobile 01[3-9] convert, +/00 international thik, baki guess na. (5) Purono new contact message latest-20 er baire hariye jeto; ekhon new age (purono age), read, replied. (6) Product er price note global latest-20 theke asto, onno product er note e hariye jeto; ekhon protita product er nijer latest. (7) BD contact guard fullwidth digit/@, ek-dot (017.12345678), colon (01712:345678) phone bypass korto; ekhon controller+mask duitai badha, time 10:30/price pass (regex node e verify). (8) BD note status (sample planned->sent) bodlanor path chilo na, duplicate guard e re-save o badha; ekhon owner/OM status update UI+route. (9) Stale BD assign form Sales er assign/follow-up muche dito; ekhon expected_updated_at lock, audit e full after. (10) BD list dead end: 200 market note e fair/sample lukiye jeto, closed partner e active hariye jeto, ager month target e cholti month hariye jeto; ekhon per-type note, active partner age, current target age. (11) BD monthly/scorecard/target/custom-range/visits UTC chilo, maser prothom 6 ghonta bhul; ekhon Dhaka. Check: JS node --check ok (resources/js/app.js), changed PHP brace/paren delta balanced, TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add 3 file e (OM/Sales/BD; PHP local nai, CI te cholbe, syntax manual check). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 30 Dec 01:22 Dhaka run (V100): 15 real guard gap — (1) OM payroll: structure off kore regenerate korle stale payslip total er baire thekeo approve+release e taka jeto; ekhon stale payslip muche jay, adjustment unlink thake, deactivated/non-staff payslip pay na. (2) Ek advance dui draft month e kata jeto, pore deya advance ager month eo katto; ekhon given_at month-end porjonto + onno unreleased run er reserve bad. (3) Money 5e4 likhle 5.00 hoye jeto; ekhon 50000 thik. (4) Unpaid leave Friday (weekly off) ar kaj kora dineo katto; ekhon sudhu working din, check-in thakle na. (5) Salary structure/advance inactive/non-staff ke deya jeto; ekhon active staff sudhu (purono structure off kora jabe). (6) Task state machine chilo na: new theke proof/QA chara approved, new/blocked theke submitted direct POST e hoto; ekhon allowed transition map. (7) Task reassign e purono assignee thread access rekhe dito, notun jon thread peto na; ekhon sync. (8) SOP page e sob staff onner task asset (buyer link/note) dekhto; ekhon non-manager sudhu nijer. (9) Sales/BD inbox theke 1:1 chat khulle /operations e giye 403 dead-end; ekhon nijer panel inbox. (10) Sales onner owned quote steal/edit/close kore target barate parto; ekhon owner/OM sudhu, unowned claim khola. (11) Closed quote target updated_at diye count hoto, note edit e purono close abar count; ekhon closed_at column (migration, backfill shoho), Dhaka month UTC boundary. (12) Check-in time UTC dekhaito (Dhaka 9 AM = 03:00 AM); ekhon Dhaka time. Notification key relative time e bodle read state hariye jeto; ekhon stable. Sales follow-up/contact list cap 20 te total dekhay. (13) BD contact guard bypass: bullet/en-dash/star/pipe phone, zero-width, Devanagari digit, 'john at gmail dot com' pass korto, note/partner/calendar raw display hoto; ekhon shared ContactGuard (controller+mask ek), display teo mask, date/time/price pass. (14) BD partner status jekono BD bodlate parto; ekhon owner/OM sudhu, form o sudhu mine. Note draft localStorage user-scoped, shared browser e onno jon dekhbe na. (15) BD cards filter follow korto na, target actual exact country match e 0 + message count hoto na, trend UTC week, purono overdue follow-up slot kheye felto; ekhon cards filtered, actual case/space-insensitive + message shoho, Dhaka week, due-soon age. Check: JS node --check ok, changed PHP brace/paren balanced, TODO/dd/dump nai. BD81 company name hidden + BD85 "Social enquiry not connected" honest note ache, fake count nai. Test add 3 file e (OM/Sales/BD; PHP local nai, CI te cholbe). Eta 300 list er baire extra, count 298/300 e thaklo (BD81 decision + BD85 connect baki). Push na, Fahad approval baki.
A-Z recheck abar 30 Dec 02:04 Dhaka run (V101): 14 real guard gap — (1) OM payroll held payslip run total e dhukto, release e jaito na, confirm/report e taka beshi dekhato; ekhon generate/adjust/hold/unhold/release sob jaygay total sudhu non-held/released. (2) Generate er pore advance cancel/adjust hole payslip net kom theke release e onno advance kete jeto; ekhon outstanding kom hole release badha, age regenerate, applyAdvance eo month-end filter. (3) Cholti month er future din er approved overtime/unpaid leave/absent agei pay/deduct hoto; ekhon aj (Dhaka) porjonto cap. (4) Demoted OM purono sob task thread inbox e rekhe pore/likhte parto; ekhon admin participant row sudhu manager ba nijer assign/pawa task e chole. (5) Task cancel hole intake 'assigned' atke hariye jeto; ekhon onno open task na thakle intake abar organised. (6) Deactivated admin purono session e blog cover dekhte parto; ekhon badha. (7) Sales shipment status update er upay chilo na, duplicate row banto; ekhon OM status/ETA update form + route, audit shoho. (8) Sales/BD quick task duplicate guard submitted/QA task dhore na; ekhon dhore. (9) Replied contact message Sales ek tap e new kore read_at muche dito; ekhon reopen sudhu OM/admin. (10) Home next deadline 12 waiting task er pichone hariye jeto; ekhon alada query. (11) BD ContactGuard bypass: "john at gmail.com", "john @ gmail dot com", # ~ ; separator phone dhukto; ekhon badha, price/time pass. (12) BD task direct create e thread/brief banto na ar due-today sokal thekei Late; ekhon TaskService diye thread+brief, due diner sesh. (13) BD market filter chip/form/country link e source/buyer/days hariye number chupchap bodle jeto; ekhon query preserve. (14) BD purono target month save hole invisible/unreachable, scorecard done task updated_at diye vul month e count, shipment list e in-transit hariye jeto; ekhon month guard, completed_at count, active-first. Check: 30 blade, 88 form, 79 POST = 79 CSRF, 97 button sob type, JS node --check ok, TODO/dd/dump nai. Test add 3 file e (OM/Sales/BD V101). Eta 300 list er baire extra, count 298/300 e thaklo. Push na, Fahad approval baki.
A-Z recheck abar 30 Dec 03:01 Dhaka run (V102): 3 dashboard alada audit, 30 real fix — OM: (1) stale page theke payroll approve/release, approval decide, payment transition abar chole advance 2 bar katto; ekhon lock diye fresh check. (2) Held payslip thakle payroll release bondho, na hole oi masher salary ar deya jeto na. (3) Demoted OM member row diye task thread dhukto; ekhon party chara access nai. (4) Task due time Dhaka hisebe save hoye UTC te thake, 6 ghonta vul sesh. (5) Attendance correction e change na thakle phantom absent row banto na, time work date er sathe milte hobe. (6) Submitted/QA task reassign bondho, quality credit onner hobe na. (7) Moddhorater por check-out/break-end ager diner open session bondho kore. (8) Leave max 62 din. (9) Friday/unpaid-leave absent e double kata nai. (10) Payment currency sudhu BDT. Sales: stale quote form guard (details/assign/status), follow-up due-soon age, WhatsApp trunk-zero number thik, amount 2 decimal + 0 na, shipment update duplicate guard, OM shipment create form (age UI chilo na), template clear korle purono link fire, last-7-days Dhaka hisab, price note e inactive/deleted product na, shipment e phone/email guard. BD: onno BD assigned quote er owner bodlate/unassign korte pare na (OM pare), shipment/target/buyer-type mask, ContactGuard fullwidth/circled digit + notun separator dhore, price list '120, 130, 140, 150' ekhon pass, website messages 30d filter chara real count (fake 0 nai), page view Dhaka date, closed partner abar add kora jay, target month +12 masher beshi na, follow-up list thekei save/clear form, show-all link filter rakhe, CSV latest-15 label, past follow-up/task date na. Check: 87 POST form = 87 CSRF, JS node --check ok, TODO/dd/dump nai, diff --check clean. Test add 3 file e (OM/Sales/BD V102). Eta 300 list er baire extra, count 298/300 e thaklo (BD81/BD85 Fahad decision/connect baki). Push na, Fahad approval baki.
Short easy text. Status honest: done = code e ache/fix hoise, pending = boro kaj ba Fahad decision.
PHP runtime local nai, tai test CI te push er somoy cholbe. JS syntax node diye check hoise.

## A-Z check summary
- Operation Manager: 26 page (Overview, Action Centre, Work Intake, Approvals, My Tasks, Assign Board, Daily Updates, Quality, Attendance, Payments, Salary, Advances, Inbox, Team Channel, Broadcast, Announcements, Employees, Roles, Dashboard Options, Audit, SOP, Business, System Health, Reports, Export/Import, Identity).
- Sales: 5 page (Home, Quotes, Inbox, Daily Updates, Attendance).
- Business Development: 5 page (Home, Market, Inbox, Daily Updates, Attendance).
- Protita page/function/click static audit hoise. Route/form CSRF check ok.

## Version dhap
- V24: readable number, real graph bar, dark mode, small icon, money card back.
- V25: OM safety confirm, valid money action, date fix, access, intake privacy.
- V26: simple assign due prefill, filter state, form guard, short text.
- V27: Sales one-tap status, search, WhatsApp fix, check-in button, daily guard, OM preview.
- V28: BD market 7/30/90 din, bar graph, short label, fast query.
- V29: notification button+swipe, Esc/outside close, footer current, presence fix.
- V30: test update + notun test (OM preview, search, range, invalid date).
- V32: OM audit pagination+count, Action Centre filter chip, announcement unpin (manager).
- V33: Inbox aria-label, maxlength, back to chats, thread auto-scroll latest (3 dashboard).
- V34: Sales contact status one-tap (new/read/replied), quote pagination+count.
- V35: BD conversion % card, ager period compare card.
- V36: test — contact status role guard, quote page, BD conversion card.
- V37: plan status update.
- V38: intake sync batch query (200 exists -> 2), Business Overview aggregate + error e —, Sales/BD count aggregate, sob page e sr-only h1, Overview greeting/Dhaka clock, test.
- V39: OM Broadcast people checkbox list (mobile 44px tap), Employees search+count+Add via Import, maxlength/label/data-label.
- V40: Sales quote count last 30 din, help text, status chip aria-pressed, search maxlength.
- V41: BD country tap filter, market CSV download, help text, aria-current.
- V42: test — employee search, broadcast checkbox, Sales 30d count, BD country filter+CSV.
- V43: footer choto label (Home/Tasks/Menu/Inbox/Check-in), notification Mark all read (badge 5+ clear), identity video/ring/glass header e, System Health real cache+queue check, Sales/BD home+inbox+attendance help text, maxlength, test.
- V44: mobile table card e column label dekhay (data-label + CSS, age header hide hole number bujha jeto na), th scope=col — 12 table, 107 cell label header er sathe milano check.
- V45: sob dashboard input e maxlength (server limit onujayi) + aria-label; password e limit na.
- V46: create form e error hole lekha thake old() — advance/approval/leave/overtime/broadcast/payment/salary/SOP/task/intake; loop form (per-row) baki.
- V47: Attendance page e Start/End break button + Leave request + Overtime request form (3 dashboard ei; Sales/BD age request pathate parto na), success/error message dekhay.
- V48: test — table label, input limit, break button, Sales leave request DB te pending.
- V49: plan status V44-V48.
- V50: OM sidebar toggle/badge/poll; Sales quote owner/amount/shipment/target/greeting/price-note/stock; BD market table/note/partner/target/page-view.
- V51: OM role password+reason, advance adjust/cancel, SOP assign, import dry-run block, attendance correction, progress; Sales reply template/quick task/photo proof; BD trend/target/follow-up/report/payslip.
- V52: notification server state, sidebar order, dark native, CSS clean, FAB duplicate kom, Bangla text, keyboard; Sales tools/payslip/inbox edit-delete/voice/offline draft; BD workspace section/filter/note/partner/target/report.
- V53: test — OM shared, Sales, BD (company hidden, contact detail reject, own payslip only).
- Merge fix: QuoteRequest fillable union + owner/assignee, Shipment unified model + migration column add, routes Sales+BD duitai, BD shipment Sales field fallback.
- V55: workflow 114 test failure fix.
- V56: live origin/main merge, plan update, push pending Fahad approval.
- V57: workflow 115 fix — BD filter + OM session test.
- V58: workflow 116 fix — OM Overview + menu te Create task button.
- V59: A-Z recheck 18:46 Dhaka, plan 3 copy sync (repo copy V56 e pichiye chilo), push na.
- V60: 19:13 run A-Z recheck + 18 input e mobile inputmode + test, push na.
- V61: 19:58 run confirm dialog @js safe (apostrophe bug) + phone/search/link input type fix + test, push na.
- V62: 20:43 run double-submit guard (3 dashboard) + lazy photo + test, push na.
- V63: 21:28 run flash message role=status/alert (50 message, 20 file) + test, push na.
- V64: 22:13 run task progress percent text + progressbar role (OM Overview/Task Board/My Tasks, Sales/BD home, BD target percent) + test, push na.
- V65: 22:58 run filter chip aria-current + GET form label + pagination page label/rel + test, push na.
- V66: 23:43 run new-tab link context label (10 link, 7 file) + test, plan sob copy sync, push na.
- V67: 29 Dec 00:28 run language toggle wiring bug fix + shared chrome toggle/notification context label + test, push na.
- V68: 29 Dec 01:13 run 16 table caption + Assign/Correct/Edit summary context label + test, push na.
- V69: 29 Dec 01:58 run inbox presence/unread/open-chat colour-only fix + decorative dot aria-hidden + test, push na.

- V70: 29 Dec 02:48 run date range min/max link (leave/export/BD market/check-in-out, shared script) + test, push na.
- V71: 29 Dec 03:28 run file upload limit label + client size/count guard (CSV/inbox/voice/photo proof, shared script) + test, push na.

- V72: 29 Dec 04:13 run heading order fix h1→h2→h3 (83 section h2, 22 sub h3, h4 nai, CSS size same) + test, push na.
- V73: 29 Dec 04:58 run popover mutual close + Esc focus return + notification empty state (shared chrome, 3 dashboard) + test, push na.

- V74: 29 Dec 05:43 run footer current hash fix (Sales/BD Home+Tasks double green) + notification swipe vertical/cancel fix + Bangla aria-label + test, push na.

- V75: 29 Dec 06:28 run per-row action context label (Email/Call company, Inbox sender+time, task/approval title, person, BD partner/note/target) + Bangla label lang attribute + test, push na.

- V76: 29 Dec 07:13 run baki per-row control context label (payment/payslip/payroll/daily/quality/announcement/progress/task-intake field/attendance correction/Sales chip-owner-note/stock/BD enquiry/action link, 15 file 65 control) + test, push na.

- V77: 29 Dec 07:58 run task asset/proof link server-side http/https only + purono unsafe link page e non-clickable + test, push na.

- V78: 29 Dec 09:28 run BD Market client CSV formula-injection guard (=,+,-,@ cell neutralize) + test, push na.

- V79: 29 Dec 10:13 run CSV UTF-8 BOM — Excel-save import BOM bad, export/template/BD CSV BOM shoho (Bangla garbled fix) + test, push na.

- V80: 29 Dec 10:58 run conditional required server rule er sathe milano (payment release/refund password initial, advance adjust amount, employee role change reason+password) + test, push na.
- V81: 29 Dec 11:08 daily run live origin/main merge (V59–V80 rekhe, attendance duplicate bad) + Task Board withCount assets + premium/print CSS polish + test, push na.
- V82: 29 Dec 11:43 run file picker type server list er sathe milano (HEIC/FLAC/SVG doomed submit bondho, 4 file input) + test, push na.
- V83: 29 Dec 12:28 run money amount max cap decimal(12,2) limit e (OM 8 field + approval, 10 input browser max) + test, push na.
- V84: 29 Dec 13:13 run search %/_ wildcard literal (Inbox/Sales/Audit) + Inbox/Audit search server cap 80 + test, push na.
- V85: 29 Dec 13:58 run array query param crash fix (QueryParam helper, 9 page, 3 dashboard) + BD impossible date checkdate + test, push na.
- V86: 29 Dec 14:43 run CSV import dry-run validation (impossible date/time, 255+ field, duplicate employee_code, task due date) + test, push na.
- V87: 29 Dec 15:28 run strict date input (DateInput helper, 19 field, 3 dashboard, impossible/free-text date reject) + test, push na.
- V88: 29 Dec 16:13 run array input cap (approval payload 50 scalar, QA checklist 100, broadcast 500, sidebar 20/50, task checklist 100 item + label 255) + test, push na.
- V89: 29 Dec 16:58 run export inverted range error + blog/quote array param guard + product search literal/cap + password max 1024 + test, push na.

## Operation Manager — 100 point (100 done, 0 pending)

1. Overview pulse number pora jay (pastel bg te dark text) V24 — **✅ done**
2. Work flow graph bar real value dekhay, 0 hole faka V24 — **✅ done**
3. Decision graph bar real value V24 — **✅ done**
4. Decision card markup remove (Fahad: remove cards) V24 — **✅ done**
5. Money card abar visible (payments/salary/advance) V24 — **✅ done**
6. Demo graph sudhu manager dekhte pare V24 — **✅ done**
7. Donut legend missing check-in alada colour V24 — **✅ done**
8. Header avatar choto 48px, proper V24 — **✅ done**
9. Section icon choto 22px V24 — **✅ done**
10. Footer icon 22px, grey contrast better V24 — **✅ done**
11. Dark mode header/footer/section dark V24 — **✅ done**
12. Dark mode notification/sheet/FAB dark V24 — **✅ done**
13. Submit button sob green na, sudhu primary green V24 — **✅ done**
14. Checklist tick square 26px, touch area 44px V24 — **✅ done**
15. Long text overflow wrap, mobile bhangbe na V24 — **✅ done**
16. Notification swipe left read, right working — **✅ done**
17. Notification Read/Working button (mouse/keyboard) V29 — **✅ done**
18. Notification Esc/outside click close V29 — **✅ done**
19. Menu sheet Esc/outside close, hidden focus bondho V29 — **✅ done**
20. FAB menu Esc/outside close V29 — **✅ done**
21. Footer current page highlight (aria-current) V29 — **✅ done**
22. Bell/menu/FAB aria-expanded V29 — **✅ done**
23. Presence heartbeat hidden tab e bondho V29 — **✅ done**
24. Presence session expire hole retry flag thake V29 — **✅ done**
25. Presence JS cache-bust version V29 — **✅ done**
26. Payment valid action sudhu status onujayi V25 — **✅ done**
27. Payment confirm dialog party+amount soho V25 — **✅ done**
28. Payment release/refund password required V25 — **✅ done**
29. Payment approve/hold/cancel server guard V25 — **✅ done**
30. Salary approve/release status onujayi button V25 — **✅ done**
31. Salary release confirm dialog total soho V25 — **✅ done**
32. Released payslip adjust/hold bondho V25 — **✅ done**
33. Salary structure/run empty state V25 — **✅ done**
34. Advance dewar age confirm V25 — **✅ done**
35. Broadcast pathanor age confirm V25 — **✅ done**
36. Employee save confirm V25 — **✅ done**
37. Import confirm dialog dry-run mone koray V25 — **✅ done**
38. Dashboard reset confirm V25 — **✅ done**
39. Attendance invalid date 500 na, fallback V25 — **✅ done**
40. Reports invalid date fallback V25 — **✅ done**
41. Audit log invalid date fallback V25 — **✅ done**
42. Roles & Control manager-only access V25 — **✅ done**
43. Business Overview manager-only access V25 — **✅ done**
44. Work Intake details non-manager dekhbe na V25 — **✅ done**
45. Assign simple: person+due+priority, extra collapsed — **✅ done**
46. Intake assign due date prefill V26 — **✅ done**
47. Board edit due date prefill V26 — **✅ done**
48. Board person filter mone thake V26 — **✅ done**
49. Board status filter dropdown V26 — **✅ done**
50. Task title old value thake error hole V26 — **✅ done**
51. Asset link type=url + maxlength V26 — **✅ done**
52. Quality checklist duplicate label problem fix V26 — **✅ done**
53. Quality rework defect reason chara jabe na V26 — **✅ done**
54. Inbox conversation khulle search/filter thake V26 — **✅ done**
55. Team Channel theke inbox e chole jay na V26 — **✅ done**
56. Reports percent faka hole —% na V26 — **✅ done**
57. Approval amount BDT format V26 — **✅ done**
58. Approval reject reason chara jabe na V26 — **✅ done**
59. Leave/overtime generic queue te decide + sync — **✅ done**
60. My Tasks proof link/note ekta lagbei V26 — **✅ done**
61. Proof link type=url V26 — **✅ done**
62. Attendance page ei check-in/out button V27 — **✅ done**
63. Daily update faka submit bondho V27 — **✅ done**
64. Daily update cut-off time dekhay V28 — **✅ done**
65. Approved daily update sob field dekhay V27 — **✅ done**
66. Daily history empty state V27 — **✅ done**
67. Needs correction note chara jabe na V27 — **✅ done**
68. Short easy empty text (All clear / Coming soon) V25-27 — **✅ done**
69. OM Sales+BD panel khule check korte pare V27 — **✅ done**
70. Sidebar group label contrast better V24 — **✅ done**
71. Note text 13px, contrast better V24 — **✅ done**
72. Graph tooltip clip hoy na V24 — **✅ done**
73. People strip scale shrink remove V24 — **✅ done**
74. CSS content-visibility jump remove V24 — **✅ done**
75. Dashboard Options toggle asole menu control kore — V50-V52 — **✅ done**
76. Dashboard Options item list real page onujayi — V50-V52 — **✅ done**
77. Employee Add via Import button + search V39 — **✅ done**
78. Employee role change password/reason — V50-V52 — **✅ done**
79. Advance cancel/adjust action — V50-V52 — **✅ done**
80. SOP template assign form e use — V50-V52 — **✅ done**
81. Identity video/ring/glass header e kaj kore V43 — **✅ done**
82. System Health real queue/cache check V43 — **✅ done**
83. Business Overview error hole 0 na, — dekhay V38 — **✅ done**
84. Import dry-run chara confirm block — V50-V52 — **✅ done**
85. Audit log pagination + count V32 — **✅ done**
86. Attendance manager correction — V50-V52 — **✅ done**
87. Sidebar badge (approval/inbox count) — V50-V52 — **✅ done**
88. Action Centre filter chip V32 — **✅ done**
89. Announcements unpin button (manager) V32 — **✅ done**
90. Broadcast checkbox list mobile easy V39 — **✅ done**
91. My Tasks progress update control — V50-V52 — **✅ done**
92. Overview greeting/clock dekhano V38 — **✅ done**
93. Header non-OM user nijer naam/photo V43 verify — **✅ done**
94. Table mobile column label (data-label) V44 — **✅ done** (sob table + CSS label dekhay)
95. Notification server read state (sob device) — V50-V52 — **✅ done**
96. CSS purono layer clean ek file e — V50-V52 — **✅ done**
97. old() create form e V46 — **✅ done** (per-row loop form baki)
98. Sob input e label (aria-label) V45 — **✅ done** (visible label kichu jaygay placeholder)
99. Refresh live update (wire:poll) — V50-V52 — **✅ done**
100. Heading h1 protita page e (screen reader) V38 — **✅ done**

## Sales — 100 point (100 done, 0 pending)

1. Home pulse number pora jay V24 — **✅ done**
2. Late task red alert clear — **✅ done**
3. Duplicate boro identity hero remove V27 — **✅ done**
4. Focus line short easy — **✅ done**
5. Quick link Inbox/Daily/Attendance — **✅ done**
6. Task checklist tick + progress — **✅ done**
7. Checklist tick square fix V24 — **✅ done**
8. Accept/Start/Blocked/Submit button — **✅ done**
9. Blocked reason required — **✅ done**
10. Proof link/note ekta lagbei V27 — **✅ done**
11. Proof link type=url V27 — **✅ done**
12. Task brief 3 line clamp V27 — **✅ done**
13. 12+ task Show all link V27 — **✅ done**
14. Check-in/out home theke — **✅ done**
15. Attendance page check-in/out V27 — **✅ done**
16. My CSV label clear V27 — **✅ done**
17. Attendance invalid date fix V25 — **✅ done**
18. Quotes status one-tap chip V27 — **✅ done**
19. Quote close confirm V27 — **✅ done**
20. Quote search company/product/country V27 — **✅ done**
21. Quote status filter V27 — **✅ done**
22. Search clear button V27 — **✅ done**
23. WhatsApp local number 880 auto V27 — **✅ done**
24. Contact WhatsApp button V27 — **✅ done**
25. Contact message dekhay, clamp V27 — **✅ done**
26. Buyer message 3 line clamp V27 — **✅ done**
27. Email/Call/WhatsApp button — **✅ done**
28. Quote count pulse readable V24 — **✅ done**
29. Inbox own chat, search/filter — **✅ done**
30. Inbox conversation filter thake V26 — **✅ done**
31. Daily update faka submit bondho V27 — **✅ done**
32. Daily cut-off time dekhay V28 — **✅ done**
33. Daily history empty state V27 — **✅ done**
34. Notification swipe + button V29 — **✅ done**
35. Notification urgent msg inbox e jay V29 — **✅ done**
36. Notification daily update page e jay V29 — **✅ done**
37. Notification check-in attendance e jay V29 — **✅ done**
38. Dark mode chrome dark V24 — **✅ done**
39. Footer current page highlight V29 — **✅ done**
40. Menu sheet Esc/outside close V29 — **✅ done**
41. FAB quick action — **✅ done**
42. Header avatar choto V24 — **✅ done**
43. Footer icon choto grey V24 — **✅ done**
44. Long company/email overflow wrap V24 — **✅ done**
45. Row small text mobile wrap V24 — **✅ done**
46. Submit button primary chara green na V24 — **✅ done**
47. Presence hidden tab beat bondho V29 — **✅ done**
48. OM Sales panel check korte pare V27 — **✅ done**
49. BD Sales panel dhukte pare na — **✅ done**
50. Money/salary page Sales e nai — **✅ done**
51. Money notification Sales e jay na — **✅ done**
52. Attendance CSV sudhu nijer — **✅ done**
53. Quote status server role check — **✅ done**
54. Empty state quotes/contacts/tasks — **✅ done**
55. Touch target 44px — **✅ done**
56. Short label New/Reviewing/Quoted/Closed — **✅ done**
57. Contact status update (read/replied) V34 — **✅ done**
58. Quote owner assign — V50-V52 — **✅ done**
59. Quote note/amount field — V50-V52 — **✅ done**
60. Quote pagination 50+ V34 — **✅ done**
61. Quote count 30 diner, all-time na V40 — **✅ done**
62. Task create simple (title+person) — V50-V52 — **✅ done**
63. Inbox ekta picker (strip ba select) — V50-V52 — **✅ done**
64. Inbox input aria-label V33 — **✅ done**
65. Inbox mobile back to list V33 — **✅ done**
66. Thread auto-scroll latest V33 — **✅ done**
67. Message edit/delete nijer — V50-V52 — **✅ done**
68. Daily update approved full view V27 — **✅ done**
69. Attendance break button page e V47 — **✅ done**
70. Leave request Sales theke V47 — **✅ done** (Attendance page theke)
71. Overtime request Sales theke V47 — **✅ done**
72. My payslip Sales e dekhano — V50-V52 — **✅ done**
73. Notification server read state — V50-V52 — **✅ done**
74. Notification badge Mark all read e 0 hoy V43 — **✅ done**
75. Sidebar group/order clean — V50-V52 — **✅ done**
76. Heading h1 screen reader V38 — **✅ done**
77. Table mobile label V44 — **✅ done** (Attendance/Daily shared table)
78. old() form value thake — V50-V52 — **✅ done**
79. Input maxlength sob jaygay V45 — **✅ done**
80. Dark mode Filament native — V50-V52 — **✅ done**
81. CSS layer clean — V50-V52 — **✅ done**
82. FAB/quick-link duplicate komano — V50-V52 — **✅ done**
83. Footer label text choto kore dekhano V43 — **✅ done**
84. Quote reply template — V50-V52 — **✅ done**
85. Buyer follow-up reminder — V50-V52 — **✅ done**
86. Product price list quick view — V50-V52 — **✅ done**
87. Shipment status view — V50-V52 — **✅ done**
88. Sales target graph — V50-V52 — **✅ done**
89. Weekly report nijer — V50-V52 — **✅ done**
90. Bangla short text option — V50-V52 — **✅ done**
91. Help text protita page e V43 — **✅ done**
92. Keyboard shortcut — V50-V52 — **✅ done**
93. Offline draft daily update — V50-V52 — **✅ done**
94. Photo proof upload task e — V50-V52 — **✅ done**
95. Voice note inbox e — V50-V52 — **✅ done**
96. Calendar deadline view — V50-V52 — **✅ done**
97. Scorecard nijer — V50-V52 — **✅ done**
98. Buyer birthday/festival greeting reminder — V50-V52 — **✅ done**
99. Price change alert Sales ke — V50-V52 — **✅ done**
100. Stock available quick check — V50-V52 — **✅ done**

## Business Development — 100 point (98 done, 2 pending)

1. Home pulse number pora jay V24 — **✅ done**
2. Late task red alert — **✅ done**
3. Duplicate identity hero remove V27 — **✅ done**
4. Focus line short — **✅ done**
5. Quick link Inbox/Daily/Attendance — **✅ done**
6. Task checklist tick — **✅ done**
7. Accept/Start/Blocked/Submit — **✅ done**
8. Proof link/note guard V27 — **✅ done**
9. 12+ task Show all V27 — **✅ done**
10. Check-in/out home + attendance V27 — **✅ done**
11. My CSV label V27 — **✅ done**
12. Market 7/30/90 din switch V28 — **✅ done**
13. Market card short label Quotes 7d V28 — **✅ done**
14. Top country bar graph V28 — **✅ done**
15. Top product bar graph V28 — **✅ done**
16. Bar real value, 0 faka V24 — **✅ done**
17. Market query fast aggregate V28 — **✅ done**
18. Latest enquiry list — **✅ done**
19. Contact details BD te nai (email/phone) — **✅ done**
20. Empty state country/product/enquiry — **✅ done**
21. Inbox own chat — **✅ done**
22. Daily update guard + cut-off V27-28 — **✅ done**
23. Notification swipe + button V29 — **✅ done**
24. Notification link thik page e V29 — **✅ done**
25. Dark mode chrome V24 — **✅ done**
26. Footer current highlight V29 — **✅ done**
27. Sheet/FAB Esc close V29 — **✅ done**
28. Header avatar choto V24 — **✅ done**
29. Footer icon choto V24 — **✅ done**
30. Overflow wrap mobile V24 — **✅ done**
31. Submit button scope fix V24 — **✅ done**
32. Presence fix V29 — **✅ done**
33. OM BD panel check pare V27 — **✅ done**
34. Sales BD panel dhukte pare na — **✅ done**
35. Money page BD te nai — **✅ done**
36. Attendance CSV nijer — **✅ done**
37. Touch 44px — **✅ done**
38. Short easy text market page — **✅ done**
39. Task brief clamp V27 — **✅ done**
40. Checklist square tick V24 — **✅ done**
41. Market note add kora — V50-V52 — **✅ done**
42. Partner/lead create — V50-V52 — **✅ done**
43. Partner list + status — V50-V52 — **✅ done**
44. Country target set — V50-V52 — **✅ done**
45. Product demand trend graph — V50-V52 — **✅ done**
46. Quote conversion rate V35 — **✅ done**
47. New market suggestion list — V50-V52 — **✅ done**
48. Competitor note — V50-V52 — **✅ done**
49. Fair/exhibition list — V50-V52 — **✅ done**
50. Buyer country map view — V50-V52 — **✅ done**
51. Enquiry assign Sales ke — V50-V52 — **✅ done**
52. Follow-up reminder — V50-V52 — **✅ done**
53. Weekly BD report — V50-V52 — **✅ done**
54. Monthly market summary PDF — V50-V52 — **✅ done**
55. Task create simple — V50-V52 — **✅ done**
56. Inbox ek picker — V50-V52 — **✅ done**
57. Inbox aria-label V33 — **✅ done**
58. Thread auto-scroll V33 — **✅ done**
59. Message edit/delete — V50-V52 — **✅ done**
60. Leave/overtime request V47 — **✅ done** (Attendance page theke, break button shoho)
61. My payslip view — V50-V52 — **✅ done**
62. Notification server state — V50-V52 — **✅ done**
63. Badge Mark all read e clear V43 — **✅ done**
64. Sidebar order clean — V50-V52 — **✅ done**
65. h1 heading V38 — **✅ done**
66. Table mobile label V44 — **✅ done** (Attendance/Daily shared table)
67. old() form — V50-V52 — **✅ done**
68. maxlength input V45 — **✅ done**
69. Dark native Filament — V50-V52 — **✅ done**
70. CSS clean — V50-V52 — **✅ done**
71. Nav duplicate komano — V50-V52 — **✅ done**
72. Footer label dekhano V43 — **✅ done**
73. Bangla text option — V50-V52 — **✅ done**
74. Help text protita page e V43 — **✅ done** (Market V41 done)
75. Calendar view — V50-V52 — **✅ done**
76. Scorecard nijer — V50-V52 — **✅ done**
77. Photo proof upload — V50-V52 — **✅ done**
78. Voice note — V50-V52 — **✅ done**
79. Offline draft — V50-V52 — **✅ done**
80. Keyboard shortcut — V50-V52 — **✅ done**
81. Company name dekhano thik kina Fahad decision — **⏳ pending — company name hidden rakha hoise, Fahad decision baki**
82. Market data export CSV V41 (latest list, contact detail chara) — **✅ done**
83. Product gap list BD view — V50-V52 — **✅ done**
84. Website visit count — V50-V52 — **✅ done**
85. Social enquiry count — **⏳ pending — social account connect nai, fake count dekhano hoy nai**
86. Price trend note — V50-V52 — **✅ done**
87. Season calendar product — V50-V52 — **✅ done**
88. Certification status view — V50-V52 — **✅ done**
89. Shipment route view — V50-V52 — **✅ done**
90. Buyer type filter — V50-V52 — **✅ done**
91. Enquiry source filter — V50-V52 — **✅ done**
92. Date custom range — V50-V52 — **✅ done**
93. Compare ager period V35 — **✅ done**
94. Goal progress bar — V50-V52 — **✅ done**
95. Embassy/trade office contact list — V50-V52 — **✅ done**
96. Import rule change alert — V50-V52 — **✅ done**
97. Packaging trend note — V50-V52 — **✅ done**
98. Buyer visit plan — V50-V52 — **✅ done**
99. Sample pathano tracker — V50-V52 — **✅ done**
100. Meeting note save — V50-V52 — **✅ done**

## Push er age Fahad decision
1. Money card Overview e back ana thik ache kina (decision card remove thakbe).
2. OM/admin Sales+BD panel khulte parbe — thik ache kina.
3. BD81: company name BD market e hidden thakbe naki dekhabe.
4. BD85: social enquiry connect korle count ashbe; ekhon honest "not connected" note.
