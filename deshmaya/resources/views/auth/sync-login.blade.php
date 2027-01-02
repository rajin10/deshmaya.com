<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Desh Maya sign in</title>
<link rel="icon" href="{{ site_favicon_url() }}" sizes="any">
<link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}?v=20270102b">
<meta name="robots" content="noindex, nofollow">
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef3ee;font-family:'Plus Jakarta Sans',Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#12241a;-webkit-font-smoothing:antialiased}
a{color:#0b5a2d}a:hover{color:#073d1e}
input:focus-visible,button:focus-visible,a:focus-visible{outline:3px solid #7cc242;outline-offset:2px}
.page{width:min(430px,100%);min-height:100dvh;margin:0 auto;display:flex;flex-direction:column;background:#fff;overflow:hidden}
@media(min-width:640px){.page{min-height:100dvh;box-shadow:0 0 40px rgba(10,66,35,.14)}}
header{position:relative;overflow:hidden;background:#0a4223;color:#fff;padding:36px 24px 58px;display:flex;flex-direction:column;gap:28px}
.leaf{position:absolute;right:-56px;top:-34px}
.brand{position:relative;display:flex;align-items:center;gap:12px}
.brand img{width:52px;height:52px;border-radius:14px;background:#fff;padding:3px;object-fit:contain}
.brand-name{display:flex;flex-direction:column}
.brand-name strong{font-size:20px;font-weight:800;letter-spacing:.5px}
.brand-name span{font-size:11px;font-weight:600;letter-spacing:5px;color:#b9e39a}
.welcome{position:relative;display:flex;flex-direction:column;gap:6px}
h1{margin:0;font-size:32px;line-height:40px;font-weight:800}
.welcome p{margin:0;font-size:15px;line-height:22px;color:#d3e8d8}
main{position:relative;margin-top:-28px;flex-grow:1;background:#fff;border-radius:28px 28px 0 0;padding:32px 24px 20px;display:flex;flex-direction:column;gap:18px}
form{display:flex;flex-direction:column;gap:18px}
.field{display:flex;flex-direction:column;gap:8px}
label{font-size:14px;font-weight:600}
input[type=email],input[type=password],input[type=text]{width:100%;height:54px;border:1.5px solid #c7d3ca;border-radius:14px;background:#f6f9f6;padding:0 16px;font-family:inherit;font-size:16px;color:#12241a}
.pw{position:relative}
.pw input{padding-right:74px}
.pw button{position:absolute;right:5px;top:5px;height:44px;min-width:60px;border:0;background:transparent;font-family:inherit;font-size:13px;font-weight:700;color:#0b5a2d;cursor:pointer}
.row{display:flex;justify-content:space-between;align-items:center;margin-top:-4px}
.remember{display:flex;align-items:center;gap:10px;min-height:44px;font-size:14px;font-weight:400;cursor:pointer}
.remember input{width:20px;height:20px;margin:0;accent-color:#0b5a2d}
.forgot{display:flex;align-items:center;min-height:44px;font-size:14px;font-weight:700;text-decoration:none}
.error{font-size:13px;line-height:19px;padding:10px 14px;border-radius:12px;background:#fdf0ee;color:#9b2c1f}
.signin{display:flex;align-items:center;justify-content:center;gap:10px;height:56px;border:0;border-radius:14px;background:#0b5a2d;color:#fff;font-family:inherit;font-size:17px;font-weight:700;cursor:pointer;width:100%}
.signin:active{opacity:.9}
.team{display:flex;align-items:center;gap:10px;padding:12px 14px;border-radius:12px;background:#eef6ea;color:#1f4d2c}
.team span{font-size:13px;line-height:18px;font-weight:500}
footer{margin-top:auto;display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#55665b}
footer a{display:flex;align-items:center;min-height:44px;text-decoration:none}
</style>
</head>
<body>
<div class="page">
  <header>
    <svg class="leaf" aria-hidden="true" width="230" height="230" viewBox="0 0 230 230"><path d="M30 200C30 90 100 30 210 30C210 140 140 200 30 200Z" fill="#115a31"/><path d="M30 200C70 150 120 105 175 68" stroke="#7cc242" stroke-width="2" fill="none"/></svg>
    <div class="brand">
      <img src="{{ site_favicon_url() }}" alt="Desh Maya logo">
      <div class="brand-name"><strong>DESH MAYA</strong><span>SYSTEM</span></div>
    </div>
    <div class="welcome">
      <h1>Welcome back</h1>
      <p>Sign in to open your dashboard.</p>
    </div>
  </header>

  <main>
    <form method="POST" action="{{ route('sync.login.store') }}">
      @csrf
      <div class="field">
        <label for="email">Email address</label>
        <input id="email" name="email" type="email" autocomplete="username" placeholder="name@example.com" value="{{ old('email') }}" required autofocus>
      </div>
      <div class="field">
        <label for="password">Password</label>
        <div class="pw">
          <input id="password" name="password" type="password" autocomplete="current-password" placeholder="Enter your password" required>
          <button type="button" id="togglePw" aria-label="Show password">Show</button>
        </div>
      </div>
      <div class="row">
        <label class="remember"><input type="checkbox" name="remember" value="1">Remember me</label>
        <a class="forgot" href="{{ url('/operations/password-reset/request') }}">Forgot password?</a>
      </div>
      @if ($errors->any())
        <div class="error" role="alert">{{ $errors->first() }}</div>
      @endif
      <button class="signin" type="submit">Sign in
        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </button>
    </form>

    <div class="team">
      <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/></svg>
      <span>For the Desh Maya team only</span>
    </div>

    <footer>
      <span>© {{ now()->year }} Desh Maya</span>
      <a href="{{ route('privacy') }}">Privacy Policy</a>
    </footer>
  </main>
</div>
<script>
document.getElementById('togglePw').addEventListener('click',function(){
  var p=document.getElementById('password');
  p.type=p.type==='password'?'text':'password';
  this.textContent=p.type==='password'?'Show':'Hide';
  this.setAttribute('aria-label',p.type==='password'?'Show password':'Hide password');
});
</script>
</body>
</html>
