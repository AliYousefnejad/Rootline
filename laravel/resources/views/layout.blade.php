<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'Rootline')</title>
<link rel="stylesheet" href="/style.css">
</head>
<body>
@auth
<header>
  <a class="brand" href="/">Rootline</a>
  <nav><a href="/">Open</a> <a href="/?status=resolved">Resolved</a></nav>
  <form method="post" action="/sign-out">@csrf<button class="plain">Sign out</button></form>
</header>
@endauth
<main>@yield('main')</main>
</body>
</html>
