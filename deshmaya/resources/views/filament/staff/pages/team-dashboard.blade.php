<x-filament-panels::page>
@php
    $maxWeekAssigned = max(1, (int) collect($week)->max('assigned'));
    $assignedPoints = [];
    $completedPoints = [];
    foreach ($week as $index => $day) {
        $x = count($week) > 1 ? 20 + ($index * 280 / (count($week) - 1)) : 160;
        $assignedY = 145 - ((int) $day['assigned'] / $maxWeekAssigned * 105);
        $completedY = 145 - ((int) $day['done'] / $maxWeekAssigned * 105);
        $assignedPoints[] = number_format($x, 1, '.', '').','.number_format($assignedY, 1, '.', '');
        $completedPoints[] = number_format($x, 1, '.', '').','.number_format($completedY, 1, '.', '');
    }
    $completedArea = implode(' ', $completedPoints).' 300,145 20,145';
    $weeklyProgress = min(100, max(0, $weekPct));
    $initialView = session()->has('daily_update_status') || session()->has('daily_update_error')
        ? 'daily'
        : (session()->has('profile_status') ? 'settings' : 'home');
@endphp
<style>
[x-cloak]{display:none!important}
body:has([data-team-dashboard]){background:#F2F8FD}
body:has([data-team-dashboard]) .fi-topbar,
body:has([data-team-dashboard]) .fi-sidebar,
body:has([data-team-dashboard]) .fi-sidebar-close-overlay,
body:has([data-team-dashboard]) .fi-layout-sidebar-toggle-btn-ctn,
body:has([data-team-dashboard]) .fi-header,
body:has([data-team-dashboard]) .fi-page-header,
body:has([data-team-dashboard]) .dm-global-header,
body:has([data-team-dashboard]) .dm-footer,
body:has([data-team-dashboard]) .dm-bottom-sheet,
body:has([data-team-dashboard]) .dm-fab-wrap,
body:has([data-team-dashboard]) .dm-shortcut-help{display:none!important}
body:has([data-team-dashboard]) .fi-layout{display:block!important}
body:has([data-team-dashboard]) .fi-main-ctn{display:block!important;width:100%!important;margin:0!important;grid-column:1/-1!important}
body:has([data-team-dashboard]) .fi-main{max-width:none!important;width:100%!important;margin:0!important;padding:0!important;transform:none!important;animation:none!important}
body:has([data-team-dashboard]) .fi-page{max-width:none!important;margin:0!important;padding:0!important}
.td{min-height:100dvh;background:#F2F8FD;color:#17261D;font-family:Arial,"Segoe UI",Roboto,Helvetica,sans-serif}
.td *{box-sizing:border-box}
.td button,.td input,.td select,.td textarea{font:inherit}
.td button{cursor:pointer}
.td [x-cloak]{display:none!important}
.tm-sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.tm-wrap{max-width:960px;margin:0 auto;padding:16px 16px calc(100px + env(safe-area-inset-bottom,0px));display:flex;flex-direction:column;gap:12px}
.tm-svg-defs{position:absolute;width:0;height:0;overflow:hidden}
.tm-header{position:sticky;top:0;z-index:4;display:flex;justify-content:space-between;align-items:center;gap:8px;padding:10px;border:1px solid #DBE8F4;border-radius:18px;background:linear-gradient(135deg,#fff,#E0F2FE 60%,#DCFCE7);box-shadow:0 10px 24px -16px rgba(3,105,161,.45)}
.tm-identity{display:flex;align-items:center;gap:10px;min-width:0;flex:1}
.tm-avatar{width:40px;height:40px;border-radius:50%;background:#E0F2FE;color:#14532D;display:grid;place-items:center;font-weight:700;overflow:hidden;flex:none}
.tm-avatar img{width:100%;height:100%;object-fit:cover}
.tm-profile-avatar{position:relative;overflow:visible;background:transparent;isolation:isolate}
.tm-profile-avatar:before{content:"";position:absolute;inset:-2px;z-index:0;border-radius:50%;background:conic-gradient(from 0deg,#15803D,#4ADE80 80deg,#DCFCE7 160deg,#15803D 235deg,#86EFAC 315deg,#15803D);box-shadow:0 2px 8px rgba(21,128,61,.16);animation:tm-avatar-ring-spin 8s linear infinite}
.tm-profile-avatar img,.tm-profile-avatar .tm-avatar-initials{position:relative;z-index:1;width:100%;height:100%;border:2px solid #fff;border-radius:50%;object-fit:cover}
.tm-avatar-initials{display:grid;place-items:center;background:#E0F2FE;color:#14532D;font-weight:700}
@keyframes tm-avatar-ring-spin{to{transform:rotate(360deg)}}
.tm-identity-copy{min-width:0}
.tm-identity-copy strong{display:flex;align-items:center;gap:5px;min-width:0;font-size:15px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tm-employee-name-text{min-width:0;overflow-wrap:anywhere}
.tm-identity-copy .tm-employee-name-text{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tm-name-badge{width:14px;height:14px;flex:none;display:inline-flex;align-items:center;justify-content:center}
.tm-name-badge svg{display:block;width:100%;height:100%;overflow:visible}
.tm-identity-copy small{display:flex;align-items:center;gap:4px;min-width:0;font-size:11px;color:#4A5B70;white-space:nowrap}
.tm-designation-icon{width:14px;height:14px;flex:none;color:#64748B}
.tm-designation-text{min-width:0;overflow:hidden;text-overflow:ellipsis}
.tm-company-label{flex:none;color:#15803D;font-weight:600;text-decoration:none}
.tm-company-label:hover{text-decoration:underline;text-underline-offset:2px}
.tm-company-label:focus-visible{outline:2px solid #15803D;outline-offset:2px;border-radius:2px}
.tm-controls{display:flex;align-items:center;gap:8px;flex:none}
.tm-control-form{position:relative;margin:0}
.tm-control-form[data-attendance-toggle]{z-index:1}
.tm-switch-tooltip{position:absolute;top:calc(100% + 10px);right:-42px;z-index:20;width:max-content;max-width:min(260px,calc(100vw - 24px));padding:8px 11px;border:1px solid #DBE8F4;border-radius:10px;background:#fff;color:#17261D;box-shadow:0 10px 24px -12px rgba(15,31,51,.35);font-size:12px;font-weight:600;line-height:1.4;text-align:center;opacity:0;transform:translateY(-5px) scale(.97);pointer-events:none;transition:opacity .18s ease,transform .18s ease}
.tm-switch-tooltip:before{content:"";position:absolute;right:51px;bottom:100%;border:6px solid transparent;border-bottom-color:#fff}
.tm-switch-tooltip[data-visible="true"]{opacity:1;transform:translateY(0) scale(1)}
.tm-switch-tooltip.is-error{border-color:#FECACA;color:#B42318}
.tm-icon-button{width:44px;height:44px;min-height:44px;padding:0;border:1px solid #C3D2C6;border-radius:12px;background:#fff;color:#17261D;display:flex;align-items:center;justify-content:center}
.tm-icon-button svg{width:18px;height:18px}
.tm-switch{width:44px;height:44px;min-height:44px;padding:0;border:0;background:transparent;display:grid;place-items:center}
.td .tm-controls .tm-switch[type=submit],
.td .tm-controls .tm-switch[type=submit]:hover,
.td .tm-controls .tm-switch[type=submit]:active{background:transparent!important;border:0!important;color:inherit!important;box-shadow:none!important}
.tm-switch-track{width:34px;height:20px;padding:3px;border-radius:12px;background:#8A9C90;display:flex;align-items:center;transition:background .15s ease}
.tm-switch-track.on{background:#15803D}
.tm-switch-knob{width:14px;height:14px;border-radius:50%;background:#fff;transition:transform .15s ease}
.tm-switch-track.on .tm-switch-knob{transform:translateX(14px)}
.tm-switch:disabled{cursor:not-allowed;opacity:.6}
.tm-welcome{margin:4px 0 0;font-size:20px;line-height:1.4}
.tm-welcome span{font-size:15px;font-weight:400;color:#4A5B70}
.tm-carousel{display:flex;gap:12px;overflow-x:auto;scroll-snap-type:x mandatory;padding-bottom:6px}
.tm-card{min-width:0;padding:16px;background:#fff;border:1px solid #DBE8F4;border-radius:16px;box-shadow:0 8px 24px -14px rgba(31,80,50,.25)}
.tm-chart-card{flex:0 0 92%;scroll-snap-align:start}
.tm-card-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:8px}
.tm-card h2{margin:0 0 12px;font-size:16px}
.tm-legend{display:flex;gap:14px;margin:4px 0;color:#4A5B70;font-size:11px}
.tm-legend span{display:flex;align-items:center;gap:5px}
.tm-legend i{width:8px;height:8px;border-radius:50%;background:#15803D}
.tm-legend .assigned{background:#0369A1}
.tm-chart{display:block;width:100%;height:auto}
.tm-goal-card{flex:0 0 92%;scroll-snap-align:start;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;background:linear-gradient(145deg,#0B3A82,#1D6FE0 60%,#38BDF8);border:0;color:#fff}
.tm-goal-card b{font-size:14px}
.tm-goal-card svg{width:100%;max-width:260px}
.tm-goal-card p{margin:0;font-size:13px}
.tm-stats{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.tm-stat{padding:12px;text-align:center}
.tm-stat b{display:block;font-size:20px}
.tm-stat span{font-size:12px;color:#4A5B70}
.tm-task-heading{display:flex;align-items:center;justify-content:space-between;gap:8px}
.tm-task-heading h2{margin:0}
.tm-date-picker{width:136px;min-height:34px;padding:5px 10px;border:1px solid #E2E8E3;border-radius:999px;background:#F8FBF8;color:#17261D;font-size:12px;box-shadow:0 1px 3px rgba(15,31,51,.05)}
.tm-date-picker:focus-visible{outline:2px solid #86EFAC;outline-offset:2px;border-color:#15803D}
.tm-date-picker::-webkit-calendar-picker-indicator{margin:0;padding:0 1px;border:0;border-radius:0;background:transparent;box-shadow:none;cursor:pointer;opacity:.72}
.tm-days{display:flex;gap:6px;overflow-x:auto;margin:8px 0;padding:2px 0 4px}
.tm-day{display:grid;flex:none;align-content:center;gap:2px;width:48px;min-width:48px;height:46px;padding:4px;border:1px solid #E2E8E3;border-radius:999px;background:#fff;color:#17261D;text-align:center;text-decoration:none;transition:background .15s ease,border-color .15s ease,transform .15s ease}
.tm-day:hover{transform:translateY(-1px);border-color:#BBF7D0;background:#F0FDF4}
.tm-day small{display:block;font-size:10px;line-height:1.1;color:#64748B}
.tm-day b{font-size:13px;line-height:1.1}
.tm-day[aria-current="date"],.tm-day.active{border-color:#15803D;background:#15803D;color:#fff;box-shadow:0 3px 8px rgba(21,128,61,.18)}
.tm-day.active small{color:#DCFCE7}
.tm-task-list{display:flex;flex-direction:column;gap:8px;padding:0;margin:0;list-style:none}
.tm-task{position:relative;display:flex;flex-direction:column;gap:8px;padding:12px;border:1px solid #EDF0F4;border-radius:18px;background:#fff;box-shadow:0 1px 2px rgba(15,31,51,.05),0 10px 30px -18px rgba(15,31,51,.22)}
.tm-task-top{display:flex;align-items:center;gap:8px;min-width:0}
.tm-task-copy{flex:1;min-width:0}
.tm-task-title,.tm-task-brief{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tm-task-title{font-size:14px;font-weight:600}
.tm-task-brief{margin-top:3px;color:#64748B;font-size:12px}
.tm-task-meta{display:flex;flex-direction:column;align-items:flex-start;gap:2px;min-width:0;color:#64748B;font-size:12px}
.tm-task-meta>span{max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tm-task-assigned{color:#64748B;font-size:11px;line-height:1.2}
.tm-view-button{width:32px;height:32px;min-height:32px;flex:none;padding:0;border:0;border-radius:8px;background:transparent;color:#64748B;display:flex;align-items:center;justify-content:center}
.tm-view-button:hover{background:#F1F5F9;color:#0F172A}
.tm-view-button svg{width:18px;height:18px}
.tm-task-controls{display:flex;align-items:center;justify-content:space-between;gap:8px;min-width:0}
.tm-status-wrap{position:relative;flex:none}
.tm-status-trigger{display:flex;align-items:center;gap:6px;min-height:36px;padding:0 4px;border:0;border-radius:8px;background:transparent;color:#17261D;font-size:12px;font-weight:600}
.tm-status-trigger:hover{background:#F1F5F9}
.tm-status-trigger svg{width:14px;height:14px;color:#475569}
.tm-status-dot,.tm-status-option-dot{width:8px;height:8px;flex:none;border-radius:50%}
.tm-status-dot-new,.tm-status-dot-accepted,.tm-status-dot-rework,.tm-status-option-todo{background:#F59E0B}
.tm-status-dot-in_progress,.tm-status-option-progress{background:#1D6FE0}
.tm-status-dot-blocked{background:#EF4444}
.tm-status-dot-submitted,.tm-status-dot-qa_review,.tm-status-option-review{background:#8B5CF6}
.tm-status-dot-approved{background:#16A34A}
.tm-status-dot-cancelled{background:#94A3B8}
.tm-status-static{display:flex;align-items:center;gap:6px;min-height:36px;padding:0 4px;color:#17261D;font-size:12px;font-weight:600}
.tm-status-menu{position:absolute;right:0;top:calc(100% + 4px);z-index:8;width:172px;padding:6px;border:1px solid #EDF0F4;border-radius:14px;background:rgba(255,255,255,.94);box-shadow:0 18px 40px -12px rgba(15,31,51,.28);backdrop-filter:blur(16px)}
.tm-status-menu form{margin:0}
.tm-status-option{display:flex;align-items:center;gap:10px;width:100%;min-height:40px;padding:0 10px;border:0;border-radius:9px;background:transparent;color:#17261D;text-align:left;font-size:13px}
.tm-status-option:hover{background:#F1F5F9}
.td .tm-status-menu .tm-status-option[type=submit]{background:transparent!important;color:#17261D!important;border:0!important;box-shadow:none!important}
.td .tm-status-menu .tm-status-option[type=submit]:hover{background:#F1F5F9!important}
.tm-task-description{margin:8px 0 0;color:#334155;font-size:14px;line-height:1.65;overflow-wrap:anywhere;white-space:pre-line}
.tm-task-detail-meta{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.tm-task-detail-meta span{padding:5px 9px;border:1px solid #E2E8F0;border-radius:999px;color:#475569;font-size:12px}
.tm-task-detail-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px;margin-top:12px}
.tm-task-detail-grid div{padding:9px 10px;border:1px solid #EDF0F4;border-radius:10px;background:#FAFCFB}
.tm-task-detail-grid dt{color:#64748B;font-size:11px}
.tm-task-detail-grid dd{margin:3px 0 0;color:#17261D;font-size:12px;font-weight:600;overflow-wrap:anywhere}
.tm-task-detail-section{margin-top:14px}
.tm-task-detail-section h3{margin:0 0 7px;color:#334155;font-size:12px;font-weight:700}
.tm-task-detail-list{display:grid;gap:6px;margin:0;padding:0;list-style:none}
.tm-task-detail-list li{padding:8px 10px;border-radius:9px;background:#F8FAFC;color:#334155;font-size:13px;line-height:1.5;overflow-wrap:anywhere}
.tm-task-detail-list a{color:#166534;text-decoration:underline;text-underline-offset:2px}
.tm-task-detail-note{margin-top:12px;padding:10px 12px;border-radius:10px;background:#F8FAFC;color:#334155;font-size:13px;line-height:1.55;overflow-wrap:anywhere}
.tm-task-proof-form{display:flex;flex-direction:column;gap:10px;margin-top:16px}
.tm-task-proof-form label{display:flex;flex-direction:column;gap:6px;color:#475569;font-size:13px}
.tm-task-proof-form input,.tm-task-proof-form textarea{width:100%;min-height:44px;padding:10px 12px;border:1px solid #CBD5E1;border-radius:9px;background:#fff;color:#17261D}
.tm-task-proof-form textarea{min-height:90px;resize:vertical}
.tm-task-proof-form input[type=file]{min-height:0;padding:9px;background:#FAFCFB}
.tm-task-proof-form small{color:#64748B;font-size:12px}
.tm-task-proof-form button{min-height:44px;padding:0 14px;border:0;border-radius:10px;background:#1D6FE0;color:#fff;font-weight:600}
.td .tm-task-proof-form button[type=submit],
.td .tm-task-proof-form button[type=submit]:hover,
.td .tm-task-proof-form button[type=submit]:active{background:#15803D!important;color:#fff!important;border:0!important;box-shadow:0 8px 16px -10px rgba(21,128,61,.55)!important}
.tm-muted{color:#4A5B70;font-size:13px}
.tm-blue-card{background:linear-gradient(135deg,#0B3A82,#1D6FE0);color:#fff;border:0}
.tm-blue-card p{margin:4px 0 0;font-size:12px}
.tm-progress{height:6px;margin-top:10px;border-radius:6px;background:rgba(255,255,255,.25);overflow:hidden}
.tm-progress span{display:block;height:100%;border-radius:inherit;background:#fff}
.tm-daily-hero{display:flex;flex-direction:column;gap:14px;padding:18px 20px;border:1px solid #DCEDE2;background:linear-gradient(135deg,#F0FDF4,#fff 78%);box-shadow:0 10px 24px -18px rgba(21,128,61,.32)}
.tm-daily-hero-head{display:flex;align-items:center;justify-content:space-between;gap:12px}
.tm-daily-hero-copy{display:flex;align-items:center;gap:12px;min-width:0}
.tm-daily-hero-icon{width:42px;height:42px;flex:none;display:grid;place-items:center;border:1px solid #BBF7D0;border-radius:13px;background:#DCFCE7;color:#15803D}
.tm-daily-hero-icon svg{width:21px;height:21px}
.tm-daily-hero-copy>div{min-width:0}
.tm-daily-hero-copy b{display:block;color:#163323;font-size:17px;line-height:1.3}
.tm-daily-hero-copy p{margin:4px 0 0;color:#526478;font-size:12px;line-height:1.45}
.tm-daily-count{min-width:74px;padding:7px 10px;border:1px solid #DCEDE2;border-radius:12px;background:rgba(255,255,255,.85);color:#14532D;text-align:center}
.tm-daily-count b{display:block;font-size:17px;line-height:1.2}
.tm-daily-count span{display:block;margin-top:2px;color:#52705D;font-size:10px;font-weight:600;letter-spacing:.04em;text-transform:uppercase}
.tm-daily-progress{height:7px;border-radius:999px;background:#DDEBE1;overflow:hidden}
.tm-daily-progress span{display:block;height:100%;border-radius:inherit;background:linear-gradient(90deg,#22C55E,#15803D);transition:width .25s ease}
.tm-daily-form{padding:16px}
.tm-daily-field-title{display:flex;align-items:center;gap:9px}
.tm-daily-field-index{width:24px;height:24px;flex:none;display:grid;place-items:center;border-radius:8px;background:#DCFCE7;color:#15803D;font-size:11px;font-weight:700}
.tm-daily-field label small{margin-left:33px;color:#64748B;font-size:12px;font-weight:400;line-height:1.4}
.tm-daily-submit{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;transition:transform .15s ease,box-shadow .15s ease}
.tm-daily-submit svg{width:17px;height:17px}
.td .tm-daily-submit[type=submit],.td .tm-daily-submit[type=submit]:hover,.td .tm-daily-submit[type=submit]:active{background:#15803D!important;color:#fff!important;border:0!important;box-shadow:0 8px 18px -10px rgba(21,128,61,.6)!important}
.td .tm-daily-submit[type=submit]:hover{transform:translateY(-1px)}
.tm-daily-fields{display:flex;flex-direction:column;gap:10px}
.tm-daily-field{border-top:3px solid #16A34A}
.tm-daily-field label,.tm-profile-form label{display:flex;flex-direction:column;gap:6px;color:#4A5B70;font-size:13px}
.tm-daily-field textarea,.tm-profile-form input{width:100%;min-height:44px;margin-top:6px;padding:10px 12px;border:1px solid #DBE8F4;border-radius:8px;background:#F2F8FD;color:#17261D}
.tm-daily-field textarea{min-height:100px;resize:vertical}
.tm-daily-field{padding:12px 14px;border:1px solid #E2E8F0;border-radius:14px;background:#FBFDFB;transition:border-color .15s ease,box-shadow .15s ease}
.tm-daily-field:focus-within{border-color:#86EFAC;box-shadow:0 0 0 3px rgba(21,128,61,.08)}
.tm-daily-field label{gap:7px;color:#1F2937;font-size:14px;font-weight:600;line-height:1.4}
.tm-daily-field textarea{min-height:92px;margin-top:3px;padding:12px 13px;border:1px solid #D8E2EC;border-radius:11px;background:#fff;color:#17261D;font-size:14px;font-weight:400;line-height:1.55;resize:vertical}
.tm-daily-field textarea::placeholder{color:#94A3B8}
.tm-daily-field textarea:focus{border-color:#22C55E;outline:none;box-shadow:0 0 0 3px rgba(34,197,94,.12)}
.tm-primary-button{min-height:48px;padding:0 16px;border:0;border-radius:14px;background:#1D6FE0;color:#fff;font-weight:600}
.tm-alert{margin-bottom:10px;padding:12px;border-radius:10px;background:#fff;color:#17261D}
.tm-alert-success{border-left:4px solid #15803D}
.tm-alert-error{color:#B42318}
.tm-message-list{display:flex;flex-direction:column;gap:8px}
.tm-message{width:100%;min-height:88px;padding:14px;border:1px solid #C3D2C6;border-radius:14px;background:#fff;box-shadow:0 2px 8px rgba(15,31,51,.08);display:flex;align-items:flex-start;gap:12px;text-align:left;text-decoration:none;color:#17261D}
.tm-message:hover,.tm-message:focus-visible{border-color:#94A3B8;background:#F8FAFC}
.tm-message:focus-visible{outline:2px solid #15803D;outline-offset:2px}
.tm-message-copy{flex:1;min-width:0}
.tm-message-copy b{display:flex;align-items:center;gap:5px;min-width:0;overflow-wrap:anywhere;color:#0F172A;font-size:15px}
.tm-message-copy>span{display:-webkit-box;overflow:hidden;margin-top:4px;color:#334155;font-size:14px;line-height:1.5;overflow-wrap:anywhere;white-space:normal;-webkit-box-orient:vertical;-webkit-line-clamp:3}
.tm-message-time{flex:none;color:#334155;font-size:12px;font-weight:600;white-space:nowrap}
.tm-modal{position:fixed;inset:0;z-index:50;display:flex;align-items:flex-end;justify-content:center;padding:16px;background:rgba(10,30,18,.4)}
.tm-modal-card{width:100%;max-width:640px;max-height:85dvh;overflow:auto;padding:22px 24px calc(20px + env(safe-area-inset-bottom,0px));border-radius:20px 20px 0 0;background:#fff}
.tm-message-body{margin:18px 0;color:#17261D;font-size:16px;line-height:1.8;white-space:pre-wrap;overflow-wrap:anywhere}
.tm-modal-head{display:flex;justify-content:space-between;align-items:center;gap:8px}
.tm-modal-head button{width:44px;height:44px;border:1px solid #C3D2C6;border-radius:10px;background:#fff}
.tm-reply-form{display:flex;gap:8px;margin-top:12px}
.tm-reply-form input{flex:1;min-width:0;min-height:44px;padding:10px;border:1px solid #C3D2C6;border-radius:8px}
.tm-reply-form button,.tm-profile-form button,.tm-signout-button{min-height:44px;padding:0 14px;border:0;border-radius:8px;background:#15803D;color:#fff;font-weight:600}
.tm-settings-grid{display:grid;grid-template-columns:1fr;gap:12px}
.tm-profile-form{display:flex;flex-direction:column;gap:12px}
.tm-profile-form input:disabled{color:#4A5B70;background:#EEF4F8}
.tm-signout-card{position:relative;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:14px;min-height:118px;border:0;color:#fff;background:linear-gradient(125deg,#0B2545,#0B3A82 62%,#1D6FE0);box-shadow:0 16px 30px -20px rgba(11,37,69,.85)}
.tm-signout-card:before{content:"";position:absolute;right:18%;top:-58px;width:170px;height:170px;border:1px solid rgba(255,255,255,.1);border-radius:50%;box-shadow:0 0 0 22px rgba(255,255,255,.035),0 0 0 45px rgba(255,255,255,.025)}
.tm-signout-copy{position:relative;z-index:1;display:flex;align-items:center;gap:12px;min-width:0}
.tm-signout-icon{width:46px;height:46px;flex:none;display:grid;place-items:center;border:1px solid rgba(255,255,255,.2);border-radius:15px;background:rgba(255,255,255,.12);color:#fff}
.tm-signout-icon svg{width:21px;height:21px}
.tm-signout-copy h2{margin:0 0 4px;color:#fff;font-size:16px}
.tm-signout-copy p{margin:0;color:#DBEAFE;font-size:12px;line-height:1.5}
.tm-signout-form{position:relative;z-index:1;flex:none;margin:0}
.tm-signout-button{display:flex;align-items:center;justify-content:center;gap:8px;min-height:44px;padding:0 14px;border:1px solid rgba(255,255,255,.7);border-radius:12px;background:#fff;color:#0B2545;font-size:13px;font-weight:700;box-shadow:0 8px 16px -10px rgba(0,0,0,.55);transition:transform .15s ease,box-shadow .15s ease}
.td .tm-signout-card .tm-signout-button[type=submit]{background:#fff!important;color:#0B2545!important;border:1px solid rgba(255,255,255,.7)!important;box-shadow:0 8px 16px -10px rgba(0,0,0,.55)!important}
.tm-signout-button:hover{transform:translateY(-1px);box-shadow:0 10px 18px -9px rgba(0,0,0,.5)}
.tm-signout-button svg{width:16px;height:16px}
.tm-nav{position:fixed;left:0;right:0;bottom:0;z-index:30;display:grid;grid-template-columns:repeat(4,1fr);gap:4px;padding:8px 8px calc(8px + env(safe-area-inset-bottom,0px));border-top:1px solid #DBE8F4;background:#fff}
.tm-nav button{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:54px;padding:0;border:0;border-radius:8px;background:transparent;color:#526478;font-size:11px}
.tm-nav button.active{color:#15803D}
.tm-nav svg{width:20px;height:20px}
@media(min-width:760px){
    .tm-carousel{overflow:visible}
    .tm-chart-card,.tm-goal-card{flex:1}
    .tm-stats{grid-template-columns:repeat(4,minmax(0,1fr))}
    .tm-daily-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
    .tm-daily-fields>.tm-muted,.tm-daily-fields>.tm-daily-field-wide,.tm-daily-fields>.tm-daily-submit{grid-column:1/-1}
    .tm-settings-grid{grid-template-columns:1fr 1fr}
    .tm-nav{left:50%;right:auto;bottom:12px;width:min(460px,calc(100% - 32px));transform:translateX(-50%);border:1px solid #DBE8F4;border-radius:14px}
    .tm-modal{align-items:center}
    .tm-modal-card{border-radius:20px}
    .tm-control-form:not([data-attendance-toggle]) .tm-icon-button,
    .tm-control-form:not([data-attendance-toggle]) .tm-icon-button:hover,
    .tm-control-form:not([data-attendance-toggle]) .tm-icon-button:active,
    .tm-control-form[data-attendance-toggle] .tm-switch,
    .tm-control-form[data-attendance-toggle] .tm-switch:hover,
    .tm-control-form[data-attendance-toggle] .tm-switch:active{background:transparent!important;border-color:transparent!important;box-shadow:none!important}
}
@media(max-width:520px){
    .tm-wrap{padding-left:12px;padding-right:12px}
    .tm-date-picker{width:132px}
}
@media(max-width:380px){
    .tm-signout-card{align-items:flex-start;flex-direction:column}
    .tm-signout-form,.tm-signout-button{width:100%}
}
@media(prefers-reduced-motion:reduce){.tm-switch-track,.tm-switch-knob,.tm-switch-tooltip{transition:none}.tm-profile-avatar:before{animation:none}}
</style>
<div class="td tm-dashboard" data-team-dashboard x-data="{view:@js($initialView)}">
  <svg class="tm-svg-defs" width="0" height="0" aria-hidden="true" focusable="false">
    <defs>
      <radialGradient id="tm-verified-fill" cx="28%" cy="22%" r="82%">
        <stop stop-color="#27F778"/>
        <stop offset=".48" stop-color="#00B94A"/>
        <stop offset="1" stop-color="#005D28"/>
      </radialGradient>
      <linearGradient id="tm-verified-rim" x1="36" y1="3" x2="36" y2="69" gradientUnits="userSpaceOnUse">
        <stop stop-color="#005A25"/>
        <stop offset=".28" stop-color="#43F17A"/>
        <stop offset=".48" stop-color="#D6FFE3"/>
        <stop offset=".7" stop-color="#00A83E"/>
        <stop offset="1" stop-color="#00441D"/>
      </linearGradient>
      <linearGradient id="tm-verified-highlight" x1="10" y1="10" x2="62" y2="62" gradientUnits="userSpaceOnUse">
        <stop stop-color="#E5FFED"/>
        <stop offset=".52" stop-color="#5CFF92"/>
        <stop offset="1" stop-color="#8CFFB2"/>
      </linearGradient>
      <filter id="tm-verified-shadow" x="-18%" y="-15%" width="136%" height="145%">
        <feDropShadow dx="0" dy="2" stdDeviation="1.8" flood-color="#003B1B" flood-opacity=".48"/>
      </filter>
      <filter id="tm-verified-check-shadow" x="-18%" y="-18%" width="136%" height="145%">
        <feDropShadow dx="1" dy="2" stdDeviation="1.5" flood-color="#003B1B" flood-opacity=".4"/>
      </filter>
      <path id="tm-verified-seal-shape" d="M36 2c6 0 10 6 15 6s10-4 14 0 0 10 3 15 2 9 2 13 1 9-2 13 1 11-3 15-9 0-14 0-9 6-15 6-10-6-15-6-10 4-14 0 0-11-3-15-2-9-2-13-1-9 2-13-1-11 3-15 9 0 14 0 9-6 15-6Z"/>
      <symbol id="tm-verified-badge" viewBox="0 0 72 72">
        <use href="#tm-verified-seal-shape" fill="url(#tm-verified-fill)" stroke="#00491F" stroke-width="2.4" filter="url(#tm-verified-shadow)"/>
        <use href="#tm-verified-seal-shape" transform="translate(3 3) scale(.917)" fill="none" stroke="url(#tm-verified-highlight)" stroke-width="1.35" opacity=".92"/>
        <path d="m21 36 10 10 21-21" fill="none" stroke="#fff" stroke-linecap="round" stroke-linejoin="round" stroke-width="8" filter="url(#tm-verified-check-shadow)"/>
      </symbol>
    </defs>
  </svg>
  <main class="tm-wrap">
    <header class="tm-header">
      <div class="tm-identity">
        <span class="tm-avatar tm-profile-avatar">@if($me['photo'])<img src="{{ $me['photo'] }}" alt="" loading="lazy" decoding="async">@else<span class="tm-avatar-initials">{{ $me['initials'] }}</span>@endif</span>
        <div class="tm-identity-copy"><strong class="tm-employee-name"><span class="tm-employee-name-text">{{ $me['name'] }}</span><span class="tm-name-badge" aria-hidden="true"><svg viewBox="0 0 72 72"><use href="#tm-verified-badge"/></svg></span></strong>
          @if(filled($me['designation']))
            <small><svg class="tm-designation-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="7" width="18" height="14" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 12h18M10 12v2h4v-2"/></svg><span class="tm-designation-text">{{ $me['designation'] }}</span><a class="tm-company-label" href="https://deshmaya.com" target="_blank" rel="noopener noreferrer" aria-label="Visit DeshMaya website (opens in new tab)">at DeshMaya</a></small>
          @endif
        </div>
      </div>
      <div class="tm-controls">
        @if($checkedIn)
          <form class="tm-control-form" method="POST" action="{{ $onBreak ? route('attendance.break.end') : route('attendance.break.start') }}">@csrf
            <button class="tm-icon-button" type="submit" aria-label="{{ $onBreak ? 'End break' : 'Take a break' }}" title="{{ $onBreak ? 'End break' : 'Take a break' }}">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8h12v6a5 5 0 0 1-5 5h-2a5 5 0 0 1-5-5zM17 9h1a3 3 0 0 1 0 6h-1M8 3v2M12 3v2"/></svg>
            </button>
          </form>
        @endif
        <form class="tm-control-form" method="POST" data-attendance-toggle action="{{ $checkedIn ? route('attendance.check-out') : route('attendance.check-in') }}">@csrf
          <button class="tm-switch" type="submit" role="switch" aria-checked="{{ $checkedIn ? 'true' : 'false' }}" aria-label="{{ $checkedIn ? 'Check out' : 'Check in' }}" title="{{ $checkedIn ? 'Check out' : 'Check in' }}">
            <span class="tm-switch-track {{ $checkedIn ? 'on' : '' }}"><span class="tm-switch-knob"></span></span>
          </button>
          <span class="tm-switch-tooltip{{ session()->has('attendance_error') ? ' is-error' : '' }}" role="{{ session()->has('attendance_error') ? 'alert' : 'status' }}" aria-live="{{ session()->has('attendance_error') ? 'assertive' : 'polite' }}" data-visible="false" data-attendance-feedback>{{ session('attendance_error') ?: session('attendance_status') }}</span>
        </form>
        <button type="button" class="tm-icon-button" aria-label="Open inbox" title="Inbox" x-on:click="view='inbox'">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8M10 21h4"/></svg>
        </button>
      </div>
    </header>
    @if(session('task_status'))
      <div class="tm-alert tm-alert-success" role="status">{{ session('task_status') }}</div>
    @endif
    @if(session('task_error'))
      <div class="tm-alert tm-alert-error" role="alert">{{ session('task_error') }}</div>
    @endif

    <section x-show="view==='home'" x-cloak aria-label="Home">
      <h1 class="tm-welcome">Hi, {{ $me['first'] }}.<br><span>What's on your mind today?</span></h1>
      <div class="tm-carousel" role="region" aria-label="Weekly progress charts">
        <section class="tm-card tm-chart-card">
          <div class="tm-card-head"><h2>Weekly progress</h2></div>
          <div class="tm-legend"><span><i></i>Completed</span><span><i class="assigned"></i>Assigned</span></div>
          <svg class="tm-chart" viewBox="0 0 320 180" role="img" aria-label="Weekly assigned and completed tasks">
            <defs>
              <linearGradient id="tm-area" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#22C55E" stop-opacity=".32"/><stop offset="1" stop-color="#38BDF8" stop-opacity="0"/></linearGradient>
              <linearGradient id="tm-line" x1="0" x2="1"><stop offset="0" stop-color="#0EA5E9"/><stop offset="1" stop-color="#16A34A"/></linearGradient>
            </defs>
            <path d="M10 40H310M10 75H310M10 110H310M10 145H310" stroke="#E4EEF7" fill="none"/>
            <polygon points="{{ $completedArea }}" fill="url(#tm-area)"/>
            <polyline points="{{ implode(' ', $assignedPoints) }}" fill="none" stroke="#38BDF8" stroke-width="2" stroke-dasharray="3 6" stroke-linecap="round" stroke-linejoin="round"/>
            <polyline points="{{ implode(' ', $completedPoints) }}" fill="none" stroke="url(#tm-line)" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
            @foreach($week as $index => $day)
              @php $chartX = count($week) > 1 ? 20 + ($index * 280 / (count($week) - 1)) : 160; @endphp
              <circle cx="{{ $chartX }}" cy="{{ 145 - ((int) $day['done'] / $maxWeekAssigned * 105) }}" r="4.5" fill="#fff" stroke="#15803D" stroke-width="2.5"/>
              <text x="{{ $chartX }}" y="168" text-anchor="middle" fill="#4A5B70" font-size="11">{{ $day['label'] }}</text>
            @endforeach
          </svg>
        </section>
        <section class="tm-card tm-goal-card" aria-label="Weekly goal">
          <b>Weekly goal</b>
          <svg viewBox="0 0 220 125" role="img" aria-label="{{ $weekDone }} of {{ $weekTotal }} weekly tasks completed">
            <defs><linearGradient id="tm-goal" x1="0" x2="1"><stop offset="0" stop-color="#BAE6FD"/><stop offset="1" stop-color="#fff"/></linearGradient></defs>
            <path d="M20 110A90 90 0 0 1 200 110" fill="none" stroke="#fff" stroke-opacity=".22" stroke-width="18" stroke-linecap="round"/>
            <path d="M20 110A90 90 0 0 1 200 110" fill="none" stroke="url(#tm-goal)" stroke-width="18" stroke-linecap="round" pathLength="100" stroke-dasharray="{{ $weeklyProgress }} 100"/>
            <text x="110" y="100" text-anchor="middle" font-size="36" font-weight="700" fill="#fff">{{ $weeklyProgress }}%</text>
          </svg>
          <p>{{ $weekDone }} of {{ $weekTotal }} tasks done, {{ max(0, $weekTotal - $weekDone) }} to go</p>
        </section>
      </div>

      <section class="tm-card" aria-labelledby="tm-tasks-title">
        <div class="tm-task-heading">
          <h2 id="tm-tasks-title">Tasks</h2>
          <form method="GET" action="{{ url('/team') }}" aria-label="Filter tasks by date">
            <label class="tm-sr-only" for="tm-date">Pick another date</label>
            <input class="tm-date-picker" id="tm-date" type="date" name="date" value="{{ $date }}" aria-label="Pick an older date" onchange="this.form.submit()">
          </form>
        </div>
        <div class="tm-days" aria-label="Choose a task date">
          @foreach($dates as $day)
            <a class="tm-day {{ $day['date'] === $date ? 'active' : '' }}" href="{{ url('/team').'?date='.urlencode($day['date']) }}" @if($day['date'] === $date) aria-current="date" @endif>
              <small>{{ $day['wd'] }}</small><b>{{ $day['num'] }}</b>
            </a>
          @endforeach
        </div>
        @forelse($tasks as $task)
          @php
            $retainedTaskId = old('task_id');
            $reopenTaskDetails = is_scalar($retainedTaskId) && (string) $retainedTaskId === (string) $task['id'];
            $taskProofUrl = $reopenTaskDetails && is_string(old('proof_url')) ? old('proof_url') : $task['proof_url'];
            $taskProofNote = $reopenTaskDetails && is_string(old('proof_note')) ? old('proof_note') : $task['proof_note'];
          @endphp
          <article class="tm-task" x-data="{open:@js($reopenTaskDetails),menuOpen:false}" x-on:keydown.escape.window="open=false;menuOpen=false">
            <div class="tm-task-top">
              <div class="tm-task-copy">
                <div class="tm-task-title" @if($task['label'] === 'Done') style="text-decoration:line-through" @endif>{{ $task['name'] }}</div>
                @if(filled($task['brief']))
                  <div class="tm-task-brief">{{ $task['brief'] }}</div>
                @endif
              </div>
              <button type="button" class="tm-view-button" aria-label="View task: {{ $task['name'] }}" title="View task details" x-on:click="open=true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
              </button>
            </div>
            <div class="tm-task-controls">
              <div class="tm-task-meta">
                <span>{{ $task['meta'] }}</span>
                <small class="tm-task-assigned">Assigned: {{ $task['assigned_at'] ?? 'Time unavailable' }}</small>
              </div>
              @if(in_array($task['status'], ['new', 'accepted', 'in_progress', 'blocked', 'rework'], true))
                <div class="tm-status-wrap" x-on:click.outside="menuOpen=false">
                  <button type="button" class="tm-status-trigger" aria-haspopup="menu" aria-expanded="false" aria-label="Change task status, current: {{ $task['label'] }}" x-bind:aria-expanded="menuOpen.toString()" x-on:click="menuOpen=!menuOpen">
                    <span class="tm-status-dot tm-status-dot-{{ $task['status'] }}" aria-hidden="true"></span>{{ $task['label'] }}
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                  </button>
                  <div class="tm-status-menu" role="menu" x-show="menuOpen" x-cloak>
                    @if(in_array($task['status'], ['new', 'rework', 'blocked'], true))
                      <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                        <input type="hidden" name="status" value="accepted">
                        <button type="submit" class="tm-status-option" role="menuitem"><span class="tm-status-option-dot tm-status-option-todo" aria-hidden="true"></span>To do</button>
                      </form>
                    @endif
                    @if(in_array($task['status'], ['accepted', 'blocked'], true))
                      <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                        <input type="hidden" name="status" value="in_progress">
                        <button type="submit" class="tm-status-option" role="menuitem"><span class="tm-status-option-dot tm-status-option-progress" aria-hidden="true"></span>In progress</button>
                      </form>
                    @endif
                    @if(in_array($task['status'], ['accepted', 'in_progress'], true))
                      <button type="button" class="tm-status-option" role="menuitem" x-on:click="menuOpen=false;open=true"><span class="tm-status-option-dot tm-status-option-review" aria-hidden="true"></span>Submit for review</button>
                    @endif
                  </div>
                </div>
              @else
                <div class="tm-status-static"><span class="tm-status-dot tm-status-dot-{{ $task['status'] }}" aria-hidden="true"></span>{{ $task['label'] }}</div>
              @endif
            </div>
            <div class="tm-modal" x-show="open" x-cloak x-on:click.self="open=false">
              <section class="tm-modal-card" role="dialog" aria-modal="true" aria-labelledby="tm-task-details-title-{{ (int) $task['id'] }}" x-on:click.stop>
                <div class="tm-modal-head">
                  <div>
                    <b id="tm-task-details-title-{{ (int) $task['id'] }}">{{ $task['name'] }}</b>
                    <div class="tm-message-time">{{ $task['meta'] }}</div>
                  </div>
                  <button type="button" aria-label="Close task details" x-on:click="open=false">Close</button>
                </div>
                <div class="tm-task-detail-meta">
                  <span>{{ $task['label'] }}</span>
                  <span>{{ $task['priority'] }} priority</span>
                  @if($task['status'] === 'blocked' && filled($task['blocked_reason']))
                    <span>Blocked</span>
                  @endif
                </div>
                <dl class="tm-task-detail-grid">
                  @if(filled($task['assigned_at']))
                    <div><dt>Assigned</dt><dd>{{ $task['assigned_at'] }}</dd></div>
                  @endif
                  @if(filled($task['assigned_by']))
                    <div><dt>Assigned by</dt><dd>{{ $task['assigned_by'] }}</dd></div>
                  @endif
                  @if(filled($task['planned_start_at']))
                    <div><dt>Planned start</dt><dd>{{ $task['planned_start_at'] }}</dd></div>
                  @endif
                  @if(filled($task['due_at']))
                    <div><dt>Due date</dt><dd>{{ $task['due_at'] }}</dd></div>
                  @endif
                </dl>
                @if(filled($task['brief']))
                  <p class="tm-task-description">{{ $task['brief'] }}</p>
                @else
                  <p class="tm-task-description">No additional description provided.</p>
                @endif
                @if(count($task['assets']))
                  <section class="tm-task-detail-section" aria-label="Task resources">
                    <h3>Task resources</h3>
                    <ul class="tm-task-detail-list">
                      @foreach($task['assets'] as $asset)
                        <li>
                          <b>{{ $asset['title'] }}</b>
                          @if(filled($asset['note']))<div>{{ $asset['note'] }}</div>@endif
                          @if(filled($asset['url']))<a href="{{ $asset['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open {{ $asset['title'] }} (opens in new tab)">Open resource (opens in new tab)</a>@endif
                        </li>
                      @endforeach
                    </ul>
                  </section>
                @endif
                @if(count($task['checklist']))
                  <section class="tm-task-detail-section" aria-label="Task checklist">
                    <h3>Checklist</h3>
                    <ul class="tm-task-detail-list">
                      @foreach($task['checklist'] as $item)
                      <li>{{ $item['is_done'] ? '[Done]' : '[ ]' }} {{ $item['label'] }}</li>
                      @endforeach
                    </ul>
                  </section>
                @endif
                @if($task['status'] === 'blocked' && filled($task['blocked_reason']))
                  <div class="tm-task-detail-note"><b>Blocked:</b> {{ $task['blocked_reason'] }}</div>
                @endif
                @if(filled($task['proof_path']) && filled($task['proof_url']))
                  <div class="tm-task-detail-note"><b>Proof attachment:</b> <a href="{{ $task['proof_url'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open task attachment (opens in new tab)">View attachment</a></div>
                @elseif(filled($task['proof_url']))
                  <div class="tm-task-detail-note"><b>Proof link:</b> <a href="{{ $task['proof_url'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open task proof (opens in new tab)">{{ $task['proof_url'] }}</a></div>
                @endif
                @if(filled($task['proof_note']))
                  <div class="tm-task-detail-note"><b>Proof note:</b> {{ $task['proof_note'] }}</div>
                @endif
                @if(in_array($task['status'], ['accepted', 'in_progress'], true))
                  <form class="tm-task-proof-form" method="POST" enctype="multipart/form-data" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                    <input type="hidden" name="task_id" value="{{ $task['id'] }}">
                    <input type="hidden" name="status" value="submitted">
                    <small>Add an explanation, attachment, or proof link before submitting for review.</small>
                    <label>Proof link
                      <input type="url" name="proof_url" inputmode="url" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="1000" placeholder="https://…" value="{{ $taskProofUrl }}">
                    </label>
                    <label>Proof note
                      <textarea name="proof_note" maxlength="2000" placeholder="Describe the completed work">{{ $taskProofNote }}</textarea>
                    </label>
                    <label>Attachment <small>Any file, up to 10 MB</small>
                      <input type="file" name="proof_attachment">
                    </label>
                    <button type="submit">Submit for review</button>
                  </form>
                @endif
              </section>
            </div>
          </article>
        @empty
          <p class="tm-muted">No tasks for this date. Pick another date.</p>
        @endforelse
      </section>

      <div class="tm-stats" aria-label="Task summary">
        @foreach($stats as $stat)
          <div class="tm-card tm-stat"><b>{{ $stat[1] }}</b><span>{{ $stat[0] }}</span></div>
        @endforeach
      </div>
    </section>

    <section x-show="view==='daily'" x-cloak aria-labelledby="tm-daily-title">
      <div class="tm-card tm-daily-hero">
        <div class="tm-daily-hero-head">
          <div class="tm-daily-hero-copy">
            <span class="tm-daily-hero-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4.5h6M9 10h6M9 14h6M9 18h3"/></svg></span>
            <div><b id="tm-daily-title">Today's update</b><p>{{ $update['date_label'] }} · A quick check-in for your day</p></div>
          </div>
          <div class="tm-daily-count" aria-label="{{ $filled }} of 3 sections completed"><b>{{ $filled }}/3</b><span>completed</span></div>
        </div>
        <div class="tm-daily-progress" role="progressbar" aria-label="Daily update completion" aria-valuemin="0" aria-valuemax="3" aria-valuenow="{{ $filled }}"><span style="width:{{ $filled * 100 / 3 }}%"></span></div>
      </div>
      @if(session('daily_update_status'))<div class="tm-card tm-alert" role="status">{{ session('daily_update_status') }}</div>@endif
      @if(session('daily_update_error'))<div class="tm-card tm-alert tm-alert-error" role="alert">{{ session('daily_update_error') }}</div>@endif
      @if($errors->any())<div class="tm-card tm-alert tm-alert-error" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
      @if(in_array($update['status'] ?? null, ['submitted', 'approved'], true))
        <section class="tm-card tm-daily-fields tm-daily-form">
          <p class="tm-muted">{{ $update['status'] === 'approved' ? 'Approved by the Operation Manager. This update is locked.' : 'Submitted. Waiting for OM review - ask OM if you need a correction.' }}</p>
          <div class="tm-daily-field"><label><span class="tm-daily-field-title"><span class="tm-daily-field-index">01</span>Today's plan</span><small>Outline the main priorities for your day.</small><textarea rows="3" readonly>{{ $update['plan'] }}</textarea></label></div>
          <div class="tm-daily-field"><label><span class="tm-daily-field-title"><span class="tm-daily-field-index">02</span>What I completed</span><small>Summarize the work you finished today.</small><textarea rows="3" readonly>{{ $update['done'] }}</textarea></label></div>
          <div class="tm-daily-field tm-daily-field-wide"><label><span class="tm-daily-field-title"><span class="tm-daily-field-index">03</span>Blockers / support needed</span><small>Share anything slowing you down or where you need help.</small><textarea rows="3" readonly>{{ $update['blockers'] }}</textarea></label></div>
        </section>
      @else
        <form class="tm-card tm-daily-fields tm-daily-form" method="POST" action="{{ route('daily-updates.store') }}">@csrf
          <input type="hidden" name="work_date" value="{{ now('Asia/Dhaka')->toDateString() }}">
          <div class="tm-daily-field"><label><span class="tm-daily-field-title"><span class="tm-daily-field-index">01</span>Today's plan</span><small>Outline the main priorities for your day.</small><textarea name="plan" rows="3" maxlength="5000" placeholder="What are the most important things you want to work on?">{{ old('plan', $update['plan']) }}</textarea></label></div>
          <div class="tm-daily-field"><label><span class="tm-daily-field-title"><span class="tm-daily-field-index">02</span>What I completed</span><small>Summarize the work you finished today.</small><textarea name="done" rows="3" maxlength="5000" placeholder="Add a short update on what you have completed so far.">{{ old('done', $update['done']) }}</textarea></label></div>
          <div class="tm-daily-field tm-daily-field-wide"><label><span class="tm-daily-field-title"><span class="tm-daily-field-index">03</span>Blockers / support needed</span><small>Share anything slowing you down or where you need help.</small><textarea name="blockers" rows="3" maxlength="5000" placeholder="Mention a blocker, or leave this blank if everything is on track.">{{ old('blockers', $update['blockers']) }}</textarea></label></div>
          <input type="hidden" name="tomorrow" value="{{ $update['tomorrow'] }}"><input type="hidden" name="status" value="submitted">
          <button class="tm-primary-button tm-daily-submit" type="submit"><span>Send update</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 2 11 13"/><path d="m22 2-7 20-4-9-9-4Z"/></svg></button>
        </form>
      @endif
    </section>

    <section x-show="view==='inbox'" x-cloak aria-labelledby="tm-inbox-title">
      <section class="tm-card">
        <h2 id="tm-inbox-title">Inbox</h2>
        @forelse($messages as $message)
          <a class="tm-message" href="{{ url('/team/inbox?conversation='.$message['id']) }}" aria-label="Open conversation with {{ $message['from'] }}">
            <span class="tm-avatar">{{ $message['initial'] }}</span>
            <span class="tm-message-copy"><b @class(['tm-employee-name' => $message['from_is_employee']])><span class="tm-employee-name-text">{{ $message['from'] }}</span>@if($message['from_is_employee'])<span class="tm-name-badge" aria-hidden="true"><svg viewBox="0 0 72 72"><use href="#tm-verified-badge"/></svg></span>@endif</b><span>{{ $message['text'] }}</span></span>
            <span class="tm-message-time">{{ $message['time'] }}</span>
          </a>
        @empty
          <p class="tm-muted">No messages yet.</p>
        @endforelse
      </section>
    </section>

    <section x-show="view==='settings'" x-cloak aria-labelledby="tm-settings-title">
      <div class="tm-settings-grid">
        <form class="tm-card tm-profile-form" method="POST" enctype="multipart/form-data" action="{{ route('profile.update') }}">@csrf
          <h2 id="tm-settings-title">Profile</h2>
          <label>Profile picture<input type="file" name="photo" accept="image/*"></label>
          <label>Name<input name="name" value="{{ old('name', $me['name']) }}" required></label>
          <label>Designation (set by admin)<input value="{{ $me['designation'] }}" disabled></label>
          <label>Phone number<input type="tel" name="phone" value="{{ old('phone', $me['phone']) }}"></label>
          <label>Email (automatic)<input value="{{ $me['email'] }}" disabled></label>
          <button type="submit">Save profile</button>
        </form>
        <section class="tm-card tm-signout-card" aria-labelledby="tm-signout-title">
          <div class="tm-signout-copy">
            <span class="tm-signout-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17l5-5-5-5M15 12H3M21 19V5a2 2 0 0 0-2-2h-5"/></svg>
            </span>
            <div><h2 id="tm-signout-title">Sign out</h2><p>Securely end your session on this device.</p></div>
          </div>
          <form class="tm-signout-form" method="POST" action="{{ url('/team/logout') }}">@csrf
            <button class="tm-signout-button" type="submit" aria-label="Sign out now">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 17l5-5-5-5M14 12H3M21 19V5a2 2 0 0 0-2-2h-5"/></svg>
              <span>Sign out now</span>
            </button>
          </form>
        </section>
      </div>
    </section>
  </main>

  <nav class="tm-nav" aria-label="Main">
    <button type="button" x-bind:class="{active:view==='home'}" x-bind:aria-current="view==='home'?'page':null" x-on:click="view='home'">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11l9-8 9 8M5 10v10h14V10"/></svg>Home
    </button>
    <button type="button" x-bind:class="{active:view==='daily'}" x-bind:aria-current="view==='daily'?'page':null" x-on:click="view='daily'">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 4h6v3H9zM7 5H5v16h14V5h-2M8 12h8M8 16h5"/></svg>Daily
    </button>
    <button type="button" x-bind:class="{active:view==='inbox'}" x-bind:aria-current="view==='inbox'?'page':null" x-on:click="view='inbox'">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM4 14h5l1 3h4l1-3h5"/></svg>Inbox
    </button>
    <button type="button" x-bind:class="{active:view==='settings'}" x-bind:aria-current="view==='settings'?'page':null" x-on:click="view='settings'">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h2M10 17h10M16 5v4M8 15v4"/></svg>Settings
    </button>
  </nav>
  <script>
    let attendanceTooltipTimer;
    const showAttendanceTooltip = (tooltip, message, isError = false) => {
      tooltip.textContent = message;
      tooltip.classList.toggle('is-error', isError);
      tooltip.setAttribute('role', isError ? 'alert' : 'status');
      tooltip.setAttribute('aria-live', isError ? 'assertive' : 'polite');
      tooltip.dataset.visible = 'true';
      clearTimeout(attendanceTooltipTimer);
      attendanceTooltipTimer = setTimeout(() => {
        tooltip.dataset.visible = 'false';
      }, 2500);
    };

    document.querySelectorAll('[data-attendance-feedback]').forEach((tooltip) => {
      const message = tooltip.textContent.trim();
      if (message) requestAnimationFrame(() => showAttendanceTooltip(
        tooltip, message, tooltip.classList.contains('is-error'),
      ));
    });

    document.addEventListener('submit', async (event) => {
      const form = event.target;
      if (!(form instanceof HTMLFormElement) || !form.matches('[data-attendance-toggle]')) return;

      const button = form.querySelector('.tm-switch');
      const track = form.querySelector('.tm-switch-track');
      const feedback = form.querySelector('[data-attendance-feedback]');
      if (!button || !track || !feedback) return;

      event.preventDefault();
      button.disabled = true;
      feedback.textContent = 'Updating attendance...';
      feedback.dataset.visible = 'true';

      try {
        const response = await fetch(form.action, {
          method: 'POST',
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: new FormData(form),
          credentials: 'same-origin',
        });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.ok) {
          throw new Error(result?.message || 'Attendance update failed. Refresh and try again.');
        }

        const checkedIn = result.checked_in === true;
        track.classList.toggle('on', checkedIn);
        button.setAttribute('aria-checked', String(checkedIn));
        button.setAttribute('aria-label', checkedIn ? 'Check out' : 'Check in');
        button.setAttribute('title', checkedIn ? 'Check out' : 'Check in');
        showAttendanceTooltip(feedback, result.message || 'Attendance updated.');
      } catch (error) {
        showAttendanceTooltip(
          feedback,
          error instanceof Error ? error.message : 'Attendance update failed. Refresh and try again.',
          true,
        );
      } finally {
        button.disabled = false;
      }
    });
  </script>
</div>
</x-filament-panels::page>
