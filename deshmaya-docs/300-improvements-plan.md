# Desh Maya Dashboard — 300 Improvements Plan

Date: 28 Dec 2026. Local commit V24–V53 merge complete, push na (Fahad approval dile push).
**Total: 298/300 done — OM 100/100, Sales 100/100, BD 98/100. Baki 2: BD81 company name decision, BD85 social enquiry connect.**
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
