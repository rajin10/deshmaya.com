<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Sign in - Desh Maya</title>
<link rel="icon" href="{{ asset('favicon.ico') }}?v=20270102b" sizes="any">
<link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}?v=20270102b">
<meta name="robots" content="noindex, nofollow">
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:#fff;color:#111;-webkit-font-smoothing:antialiased;min-height:100dvh}
.hero{position:relative;height:190px;overflow:hidden;background:linear-gradient(100deg,#dff3ff 0%,#a8d8ff 22%,#7b7ff2 45%,#c86dd7 62%,#ff7eb6 78%,#ffd9a0 100%)}
.hero::after{content:"";position:absolute;inset:0;background:radial-gradient(420px 200px at 78% 20%,rgba(255,255,255,.55),transparent 65%),radial-gradient(360px 220px at 18% 90%,rgba(255,255,255,.5),transparent 65%)}
.brand{position:absolute;z-index:2;top:34px;left:22px;display:flex;align-items:center;gap:8px;font-size:27px;font-weight:800;letter-spacing:-.03em;color:#0b0b0f}
.brand svg{width:30px;height:30px}
.wrap{max-width:460px;margin:-58px auto 0;padding:0 18px 28px;position:relative;z-index:3}
.card{background:#fff;border:1px solid #ececec;border-radius:18px;box-shadow:0 12px 34px rgba(16,24,40,.10);padding:38px 26px 30px}
h1{font-size:27px;font-weight:700;letter-spacing:-.02em;text-align:center}
.sub{margin-top:10px;text-align:center;color:#555;font-size:15.5px;line-height:1.45}
.google{margin-top:30px;width:100%;height:52px;border:1px solid #dedede;border-radius:10px;background:#fff;font:inherit;font-size:15.5px;font-weight:500;color:#222;display:flex;align-items:center;justify-content:center;gap:10px;cursor:pointer}
.google:active{background:#f7f7f7}
.note{display:none;margin-top:10px;text-align:center;font-size:13px;color:#8a5a00}
.divider{display:flex;align-items:center;gap:14px;margin:26px 0 4px;color:#444;font-size:14px}
.divider::before,.divider::after{content:"";flex:1;height:1px;background:#e3e3e3}
label{display:block;margin:22px 0 9px;font-size:15px;font-weight:500}
input[type=email],input[type=password],input[type=text]{width:100%;height:52px;border:1px solid #d8d8d8;border-radius:10px;padding:0 14px;font:inherit;font-size:16px;color:#111;background:#fff;outline:none}
input::placeholder{color:#7a7a7a}
input:focus{border-color:#111;box-shadow:0 0 0 3px rgba(17,17,17,.08)}
.pw{position:relative}
.pw button{position:absolute;right:8px;top:50%;transform:translateY(-50%);border:0;background:none;width:38px;height:38px;cursor:pointer;color:#666;display:flex;align-items:center;justify-content:center}
.row{display:flex;align-items:center;justify-content:space-between;margin-top:16px;font-size:14px}
.row label{margin:0;display:flex;align-items:center;gap:7px;font-weight:400;color:#333}
.row a{color:#111;text-decoration:none;font-weight:500}
.continue{margin-top:26px;width:100%;height:54px;border:0;border-radius:10px;background:#0a0a0a;color:#fff;font:inherit;font-size:16px;font-weight:600;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:10px}
.continue:active{opacity:.88}
.error{margin-top:18px;background:#fff1f1;border:1px solid #f3c2c2;color:#8f1d1d;border-radius:10px;padding:11px 13px;font-size:14px;line-height:1.4}
.foot{margin-top:22px;text-align:center;color:#555;font-size:14.5px}
.legal{max-width:460px;margin:8px auto 0;padding:0 22px 34px;color:#555;font-size:14.5px;line-height:2}
.legal span{margin-right:34px}
@media(min-width:640px){.hero{height:230px}.brand{left:40px;top:42px}.card{padding:44px 40px 36px}}
</style>
</head>
<body>
<header class="hero">
  <div class="brand" aria-label="Desh Maya">
    <svg viewBox="0 0 32 32" fill="none" aria-hidden="true"><path d="M6 27V15a10 10 0 0 1 20 0v12h-6V15a4 4 0 0 0-8 0v12H6z" fill="#0b0b0f"/><path d="M16 3c2.8 2.2 4 4.6 3.6 7.4C17 10 15.2 8.4 14.4 5.8 14.8 4.7 15.4 3.8 16 3z" fill="#159947"/></svg>
    Desh&nbsp;Maya
  </div>
</header>

<main class="wrap">
  <section class="card">
    <h1>Welcome back</h1>
    <p class="sub">Welcome! Please fill in the details to get started.</p>

    <button class="google" type="button" id="googleBtn">
      <svg width="20" height="20" viewBox="0 0 48 48" aria-hidden="true"><path fill="#FFC107" d="M43.6 20.1H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 8 3l5.7-5.7C34.3 6.1 29.3 4 24 4 13 4 4 13 4 24s9 20 20 20 20-9 20-20c0-1.3-.1-2.6-.4-3.9z"/><path fill="#FF3D00" d="m6.3 14.7 6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 8 3l5.7-5.7C34.3 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z"/><path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-8l-6.5 5C9.5 39.6 16.2 44 24 44z"/><path fill="#1976D2" d="M43.6 20.1H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C36.9 39.2 44 34 44 24c0-1.3-.1-2.6-.4-3.9z"/></svg>
      Continue with Google
    </button>
    <p class="note" id="googleNote">Google login is not connected yet. Please sign in with your email.</p>

    <div class="divider">or</div>

    @if ($errors->any())
      <div class="error" role="alert">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('sync.login.store') }}">
      @csrf
      <label for="email">Email address</label>
      <input id="email" name="email" type="email" value="{{ old('email') }}"
             placeholder="Enter your email address" autocomplete="username" required autofocus>

      <label for="password">Password</label>
      <div class="pw">
        <input id="password" name="password" type="password"
               placeholder="Enter your password" autocomplete="current-password" required>
        <button type="button" id="togglePw" aria-label="Show password">
          <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>

      <div class="row">
        <label><input type="checkbox" name="remember" value="1"> Remember me</label>
        <a href="{{ url('/operations/password-reset/request') }}">Forgot password?</a>
      </div>

      <button class="continue" type="submit">Continue
        <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
      </button>
    </form>

    <p class="foot">Desh Maya team only. Your dashboard opens after sign in.</p>
  </section>
</main>

<footer class="legal">
  <span>© {{ now()->year }} Desh Maya</span>
  <span>Privacy Policy</span><br>
  Terms and Conditions
</footer>

<script>
document.getElementById('googleBtn').addEventListener('click',function(){
  document.getElementById('googleNote').style.display='block';
});
document.getElementById('togglePw').addEventListener('click',function(){
  var p=document.getElementById('password');
  p.type=p.type==='password'?'text':'password';
  this.setAttribute('aria-label',p.type==='password'?'Show password':'Hide password');
});
</script>
</body>
</html>
