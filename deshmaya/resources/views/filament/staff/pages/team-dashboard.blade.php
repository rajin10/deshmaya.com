<x-filament-panels::page>
    {{-- V153: old input middleware filter kore; blade re-flash old value dhore rakhto. --}}
<style>
.td{font-family:Sora,Inter,system-ui,sans-serif;color:#17261D;max-width:560px;margin:0 auto;padding-bottom:84px}
.td .head{display:flex;align-items:center;gap:12px}.td .ava{width:46px;height:46px;border-radius:50%;background:#0B3A82;color:#fff;display:grid;place-items:center;font-weight:700;overflow:hidden}.td .ava img{width:100%;height:100%;object-fit:cover}
.td .card{background:#fff;border:1px solid #E3EAF2;border-radius:20px;padding:18px;margin-top:14px;box-shadow:0 8px 24px rgba(11,58,130,.06)}
.td h1{font-size:26px;margin:16px 0 4px}.td .muted{color:#4A5B70;font-size:13px}.td .row{display:flex;justify-content:space-between;align-items:center;gap:10px}
.td .bars{display:flex;gap:10px;align-items:end;height:130px;margin-top:14px}.td .bar{flex:1;text-align:center;font-size:11px;color:#4A5B70}.td .cols{display:flex;gap:3px;align-items:end;justify-content:center;height:96px}.td .col{width:12px;border-radius:6px 6px 0 0}
.td .goal{font-size:42px;font-weight:800;color:#15803D}.td .dates{display:flex;gap:8px;overflow-x:auto;padding:4px 0}.td .date{min-width:52px;text-align:center;padding:10px 6px;border-radius:14px;border:1px solid #E3EAF2;color:#17261D;text-decoration:none}.td .date.on{background:#0B3A82;color:#fff}
.td .task{display:flex;justify-content:space-between;gap:12px;padding:14px 0;border-bottom:1px solid #EEF3F8}.td select,.td textarea,.td input{width:100%;border:1px solid #D7E2EE;border-radius:12px;padding:11px;margin-top:6px;background:#fff;color:#17261D}
.td button,.td .btn{background:#15803D;color:#fff;border:0;border-radius:12px;padding:11px 16px;font-weight:700;cursor:pointer}.td .blue{background:linear-gradient(135deg,#0B3A82,#1D6FE0);color:#fff;border:0}
.td .stats{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;text-align:center}.td .stats b{font-size:20px;display:block}
.td .msg{display:flex;gap:12px;padding:14px 0;border-bottom:1px solid #EEF3F8}.td .nav{position:fixed;left:50%;transform:translateX(-50%);bottom:0;width:min(560px,100%);background:#fff;border-top:1px solid #E3EAF2;display:grid;grid-template-columns:repeat(4,1fr);z-index:30}.td .nav button{background:none;color:#4A5B70;border-radius:0;padding:12px 4px;font-size:12px}.td .nav button.on{color:#0B3A82}
.td .view{display:none}.td .view.on{display:block}.td label{font-size:13px;font-weight:600;display:block;margin-top:14px}
</style>
<div class="td" x-data="{view:'home'}">
  <div class="head">
    <div class="ava">@if($me['photo'])<img src="{{ $me['photo'] }}" alt="" loading="lazy" decoding="async">@else{{ $me['initials'] }}@endif</div>
    <div style="flex:1"><b>Desh Maya team dashboard</b><div class="muted">{{ $me['name'] }} · {{ $me['designation'] }}</div></div>
    <form method="POST" action="{{ $checkedIn ? route('attendance.check-out') : route('attendance.check-in') }}">@csrf
      <button type="submit" aria-label="{{ $checkedIn ? 'Check out' : 'Check in' }}" title="{{ $checkedIn ? 'Check out' : 'Check in' }}">{{ $checkedIn ? '● Checked in' : ($checkedOut ? '○ Checked out' : '○ Check in') }}</button>
    </form>
  </div>

  <section class="view" :class="{on:view==='home'}">
    {{-- V161: task submit er result dekha jeto na. --}}
    @if (session('task_status'))<div class="card" role="status">{{ session('task_status') }}</div>@endif
    @if (session('task_error'))<div class="card" role="alert" style="color:#B42318">{{ session('task_error') }}</div>@endif
    @if ($errors->any())<div class="card" role="alert" style="color:#B42318">@foreach ($errors->all() as $error)<p style="margin:4px 0">{{ $error }}</p>@endforeach</div>@endif
    <h1>Hi, {{ $me['first'] }}.</h1><div class="muted">What's on your mind today?</div>
    <div class="card"><div class="row"><b>Weekly progress</b><span class="muted">● Completed&nbsp; ● Assigned</span></div>
      <div class="bars">@foreach($week as $d)<div class="bar"><div class="cols"><div class="col" style="height:{{ max(4,$d['done']*14) }}px;background:#15803D"></div><div class="col" style="height:{{ max(4,$d['assigned']*14) }}px;background:#BFD7F5"></div></div>{{ $d['label'] }}<br>{{ $d['done'] }}/{{ $d['assigned'] }}</div>@endforeach</div>
    </div>
    <div class="card row"><div><b>Weekly goal</b><div class="muted">{{ $weekDone }} of {{ $weekTotal }} tasks done, {{ max(0,$weekTotal-$weekDone) }} to go</div></div><div class="goal">{{ $weekPct }}%</div></div>
    <div class="card"><div class="stats">@foreach($stats as $s)<div><b>{{ $s[1] }}</b><span class="muted">{{ $s[0] }}</span></div>@endforeach</div></div>
    <div class="card"><b>Tasks</b>
      <div class="dates">@foreach($dates as $d)<a class="date {{ $d['date']===$date?'on':'' }}" href="?date={{ $d['date'] }}">{{ $d['wd'] }}<br><b>{{ $d['num'] }}</b></a>@endforeach</div>
      @forelse($tasks as $t)
        <div class="task"><div><b style="{{ $t['label']==='Done'?'text-decoration:line-through':'' }}">{{ $t['name'] }}</b><div class="muted">{{ $t['meta'] }} · {{ $t['label'] }}</div></div>
        @if(!in_array($t['status'],['approved','cancelled','submitted','qa_review']))
        <form method="POST" action="{{ route('tasks.transition',$t['id']) }}">@csrf
          {{-- V136: Review/Complete e proof lage, age field-i chilo na tai submit hoto na. --}}
          @if(in_array($t['status'],['accepted','in_progress']))
          <input type="url" name="proof_url" inputmode="url" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="1000" placeholder="Proof link (for Review)" aria-label="Proof link">
          <input type="text" name="proof_note" maxlength="2000" placeholder="Proof note" aria-label="Proof note">
          @endif
          <select name="status" onchange="this.form.submit()" aria-label="Task status">
            <option value="">Status</option>
            @if(in_array($t['status'],['new','rework','blocked']))<option value="accepted">To do</option>@endif
            @if(in_array($t['status'],['accepted','blocked']))<option value="in_progress">In progress</option>@endif
            @if(in_array($t['status'],['accepted','in_progress']))<option value="submitted">Review / Complete</option>@endif
          </select></form>@endif</div>
      @empty<p class="muted">No tasks for this date. Pick another date.</p>@endforelse
    </div>
  </section>

  <section class="view" :class="{on:view==='daily'}">
    <div class="card blue"><b style="font-size:17px">Today's update</b><div style="font-size:12px;margin-top:4px">{{ $update['date_label'] }}. {{ $filled }} of 3 filled.</div></div>
    {{-- V137: flash dekha jeto na — submit holo ki na bojha jeto na. --}}
    @if (session('daily_update_status'))<div class="card" role="status">{{ session('daily_update_status') }}</div>@endif
    @if (session('daily_update_error'))<div class="card" role="alert" style="color:#B42318">{{ session('daily_update_error') }}</div>@endif

    @if (in_array($update['status'] ?? null, ['submitted', 'approved'], true))
      {{-- V137: submitted/approved eo editable form chilo, service save nito na (Operations view er moto read-only). --}}
      <div class="card">
        <p class="muted" style="margin-top:0">{{ $update['status'] === 'approved' ? 'Approved by the Operation Manager. This update is locked.' : 'Submitted. Waiting for OM review — ask OM if you need a correction.' }}</p>
        <label>Today's plan<textarea rows="3" readonly>{{ $update['plan'] }}</textarea></label>
        <label>What I completed<textarea rows="3" readonly>{{ $update['done'] }}</textarea></label>
        <label>Blockers / support needed<textarea rows="3" readonly>{{ $update['blockers'] }}</textarea></label>
      </div>
    @else
    <form class="card" method="POST" action="{{ route('daily-updates.store') }}">@csrf
      {{-- V137: moddho-rater age khola form porer din submit hole bhul diner update hoto — date lock. --}}
      <input type="hidden" name="work_date" value="{{ now('Asia/Dhaka')->toDateString() }}">
      <label>Today's plan<textarea name="plan" rows="3" maxlength="5000">{{ old('plan', $update['plan']) }}</textarea></label>
      <label>What I completed<textarea name="done" rows="3" maxlength="5000">{{ old('done', $update['done']) }}</textarea></label>
      <label>Blockers / support needed<textarea name="blockers" rows="3" maxlength="5000">{{ old('blockers', $update['blockers']) }}</textarea></label>
      <input type="hidden" name="tomorrow" value="{{ $update['tomorrow'] }}"><input type="hidden" name="status" value="submitted">
      <button style="margin-top:16px">Send update</button>
    </form>
    @endif
  </section>

  <section class="view" :class="{on:view==='inbox'}">
    <div class="card"><b>Inbox</b>
    @forelse($messages as $m)<div class="msg"><div class="ava">{{ $m['initial'] }}</div><div style="flex:1"><div class="row"><b>{{ $m['from'] }}</b><span class="muted">{{ $m['time'] }}</span></div><div class="muted">{{ $m['text'] }}</div>
      <form method="POST" action="{{ route('conversations.messages.store',$m['id']) }}" style="display:flex;gap:8px">@csrf<input name="body" required placeholder="Reply"><button>Send</button></form></div></div>
    @empty<p class="muted">No messages yet.</p>@endforelse</div>
  </section>

  <section class="view" :class="{on:view==='settings'}">
    <form class="card" method="POST" enctype="multipart/form-data" action="{{ route('profile.update') }}">@csrf
      <b>Profile</b>
      <label>Profile picture<input type="file" name="photo" accept="image/*"></label>
      <label>Name<input name="name" value="{{ $me['name'] }}" required></label>
      <label>Designation (set by admin)<input value="{{ $me['designation'] }}" disabled></label>
      <label>Phone number<input name="phone" value="{{ $me['phone'] }}"></label>
      <label>Email (automatic)<input value="{{ $me['email'] }}" disabled></label>
      <button style="margin-top:16px">Save profile</button>
    </form>
  </section>

  <nav class="nav">
    <button :class="{on:view==='home'}" @click="view='home'">⌂<br>Home</button>
    <button :class="{on:view==='daily'}" @click="view='daily'">▤<br>Daily</button>
    <button :class="{on:view==='inbox'}" @click="view='inbox'">✉<br>Inbox</button>
    <button :class="{on:view==='settings'}" @click="view='settings'">⚙<br>Settings</button>
  </nav>
</div>
</x-filament-panels::page>
