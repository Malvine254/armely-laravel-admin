<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Confirm unsubscribe</title>
</head>
<body>
    <main>
        <h1>Unsubscribe from Armely updates</h1>
        <p>Click below to confirm that you no longer want these emails.</p>
        <form method="post" action="{{ $action }}">
            @csrf
            <button type="submit">Unsubscribe</button>
        </form>
    </main>
</body>
</html>
