<!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<meta name="robots" content="noindex, nofollow">
	<meta name="referrer" content="no-referrer">
	<meta name="theme-color" content="#2B1B14">
	<meta name="csrf-token" content="{{ csrf_token() }}">
	<title>@yield('title')</title>
	@fonts
	@vite(['resources/css/studio-preview.css', 'resources/js/studio-preview.js'])
</head>
<body>
	@yield('body')
</body>
</html>
