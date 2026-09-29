{{--
    Name, icon and colours for adding Foodpecker to a phone's home screen.
    The manifest keeps the browser's bar ("minimal-ui"): Foodpecker has no
    live updates, so reloading and going back must stay at hand.
--}}
<link rel="manifest" href="{{ asset('manifest.json') }}">
<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
<meta name="apple-mobile-web-app-title" content="Foodpecker">
<meta name="theme-color" media="(prefers-color-scheme: light)" content="#ffffff">
<meta name="theme-color" media="(prefers-color-scheme: dark)" content="#18181b">
