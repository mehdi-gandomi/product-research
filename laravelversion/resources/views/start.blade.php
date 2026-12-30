<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('shop.landing.meta_title') }}</title>
<meta name="description" content="{{ __('shop.landing.meta_description') }}">
<link rel="stylesheet" href="/font.css">
<link rel="stylesheet" href="/landing.css">
</head>
<body>
<header class="site-header">
<nav class="wrap" aria-label="{{ __('shop.app.name') }}">
<a class="brand" href="/">{{ __('shop.app.name') }}</a>
<div class="nav-links">
<a href="#features">{{ __('shop.landing.nav_features') }}</a>
<a href="#how">{{ __('shop.landing.nav_how') }}</a>
<a href="#pricing">{{ __('shop.landing.nav_pricing') }}</a>
<a href="#faq">{{ __('shop.landing.nav_faq') }}</a>
</div>
<div class="nav-actions">
<a href="/admin/login">{{ __('shop.landing.login') }}</a>
<a class="btn btn-primary" href="/admin/register">{{ __('shop.landing.register') }}</a>
</div>
</nav>
</header>
<main>
<section class="hero wrap">
<div class="hero-copy">
<p class="kicker">{{ __('shop.landing.hero_kicker') }}</p>
<h1>{{ __('shop.landing.hero_title') }}</h1>
<p class="lead">{{ __('shop.landing.hero_body') }}</p>
<div class="hero-actions">
<a class="btn btn-primary btn-large" href="/admin/register">{{ __('shop.landing.hero_cta') }}</a>
<a class="btn btn-ghost btn-large" href="#features">{{ __('shop.landing.hero_secondary') }}</a>
</div>
<p class="hero-note">{{ __('shop.landing.hero_note') }}</p>
</div>
<div class="board-preview" aria-label="{{ __('shop.landing.board_preview_title') }}">
<h2>{{ __('shop.landing.board_preview_title') }}</h2>
<div class="preview-columns">
@foreach(['new','confirmed','preparing','shipped'] as $stage)
<div class="preview-column">
<span class="preview-stage">{{ __('shop.stages.'.$stage) }}</span>
<span class="preview-card"><b>{{ __('shop.next_actions.'.$stage) }}</b><small>{{ __('shop.common.balance') }} · {{ __('shop.common.next_action') }}</small></span>
<span class="preview-card muted"><b>{{ __('shop.tabs.orders') }}</b><small>{{ __('shop.channels.instagram') }} · {{ __('shop.channels.telegram') }}</small></span>
</div>
@endforeach
</div>
<p class="preview-note">{{ __('shop.landing.board_preview_note') }}</p>
</div>
</section>

<section class="section wrap" id="problem">
<h2>{{ __('shop.landing.problem_title') }}</h2>
<p class="section-lead">{{ __('shop.landing.problem_body') }}</p>
<ul class="problem-list">
@foreach(__('shop.landing.problems') as $problem)<li>{{ $problem }}</li>@endforeach
</ul>
</section>

<section class="section wrap" id="features">
<h2>{{ __('shop.landing.features_title') }}</h2>
<div class="card-grid">
@foreach(__('shop.landing.features') as $feature)
<article class="card"><h3>{{ $feature['title'] }}</h3><p>{{ $feature['body'] }}</p></article>
@endforeach
</div>
</section>

<section class="section wrap" id="modules">
<h2>{{ __('shop.landing.modules_title') }}</h2>
<p class="section-lead">{{ __('shop.landing.modules_body') }}</p>
<div class="card-grid modules">
@foreach(__('shop.landing.modules') as $module)
<article class="card"><h3>{{ $module['name'] }}</h3><p>{{ $module['body'] }}</p></article>
@endforeach
</div>
</section>

<section class="section wrap" id="how">
<h2>{{ __('shop.landing.how_title') }}</h2>
<div class="card-grid steps">
@foreach(__('shop.landing.how_steps') as $step)
<article class="card"><h3>{{ $step['title'] }}</h3><p>{{ $step['body'] }}</p></article>
@endforeach
</div>
</section>

<section class="section wrap" id="pricing">
<h2>{{ __('shop.landing.pricing_title') }}</h2>
<p class="section-lead">{{ __('shop.landing.pricing_note') }}</p>
<div class="card-grid plans">
@foreach(__('shop.landing.plans') as $plan)
<article class="card plan">
<h3>{{ $plan['name'] }}</h3>
<p class="price">{{ $plan['price'] }}</p>
<p>{{ $plan['body'] }}</p>
<a class="btn btn-primary" href="/admin/register">{{ $plan['cta'] }}</a>
</article>
@endforeach
</div>
</section>

<section class="section wrap" id="faq">
<h2>{{ __('shop.landing.faq_title') }}</h2>
<div class="faq-list">
@foreach(__('shop.landing.faqs') as $faq)
<details class="faq"><summary>{{ $faq['q'] }}</summary><p>{{ $faq['a'] }}</p></details>
@endforeach
</div>
</section>

<section class="final wrap">
<h2>{{ __('shop.landing.final_title') }}</h2>
<p>{{ __('shop.landing.final_body') }}</p>
<a class="btn btn-primary btn-large" href="/admin/register">{{ __('shop.landing.hero_cta') }}</a>
</section>
</main>
<footer class="site-footer">
<div class="wrap footer-grid">
<div><a class="brand" href="/">{{ __('shop.app.name') }}</a><p>{{ __('shop.landing.footer_about') }}</p></div>
<nav aria-label="{{ __('shop.landing.footer_product') }}">
<h3>{{ __('shop.landing.footer_product') }}</h3>
<a href="#features">{{ __('shop.landing.nav_features') }}</a>
<a href="#pricing">{{ __('shop.landing.nav_pricing') }}</a>
<a href="#faq">{{ __('shop.landing.nav_faq') }}</a>
</nav>
<nav aria-label="{{ __('shop.landing.footer_account') }}">
<h3>{{ __('shop.landing.footer_account') }}</h3>
<a href="/admin/login">{{ __('shop.landing.login') }}</a>
<a href="/admin/register">{{ __('shop.landing.register') }}</a>
<a href="/admin">{{ __('shop.landing.footer_panel') }}</a>
</nav>
</div>
<div class="wrap footer-bottom">{{ __('shop.app.name') }} · {{ __('shop.landing.footer_rights') }}</div>
</footer>
</body>
</html>
