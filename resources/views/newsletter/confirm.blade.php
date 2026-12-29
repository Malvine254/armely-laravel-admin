<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Confirm newsletter subscription</title>
</head>
<body>
    <main>
        <h1>Confirm your newsletter subscription</h1>
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @else
        <p>Click confirm to receive Armely newsletter updates.</p>
        @if ($errors->any())
            <p role="alert">This confirmation link is invalid or has expired. Please request a new one.</p>
        @endif
        <form method="post" action="{{ route('newsletter.confirm.submit', [], false) }}">
            @csrf
            <label for="token">Confirmation code</label>
            <input id="token" name="token" type="text" required autocomplete="off">
            <button type="submit">Confirm subscription</button>
        </form>
        <p>If the code is not filled in, copy the part of your confirmation link after the # symbol.</p>
        @endif
    </main>
    <script>
        (function () {
            var token = window.location.hash.slice(1);
            if (/^[a-f0-9]{64}$/.test(token)) {
                document.getElementById('token').value = token;
                window.history.replaceState(null, '', window.location.pathname);
            }
        }());
    </script>
</body>
</html>
