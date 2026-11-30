@extends('layouts.public')

@section('title', 'Case Studies | Microsoft Data and AI Results | Armely')
@section('meta_description', 'See how Armely has delivered Microsoft Fabric, Power BI, Copilot, and Power Platform results for healthcare, energy, state and local government, legal social services, transportation and logistics, and agriculture clients. Download case studies.')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/case-studies-modern.css') }}">
<link rel="stylesheet" href="{{ asset('css/case-studies-refresh.css') }}?v={{ @filemtime(public_path('css/case-studies-refresh.css')) }}">
<style>
.case-lead-section {
	background: #f8f9fa;
	padding: 70px 0;
}
.case-lead-card {
	background: #fff;
	border: 1px solid #e3ebfa;
	border-radius: 16px;
	box-shadow: 0 14px 34px rgba(47, 85, 151, 0.12);
	padding: 28px 24px;
}
.case-lead-title {
	font-size: 1.85rem;
	color: #1e3a6d;
	font-weight: 800;
	margin-bottom: 10px;
}
.case-lead-subtitle {
	font-size: 1.02rem;
	color: #55657d;
	margin-bottom: 24px;
}
.case-lead-note {
	font-size: 0.9rem;
	color: #6a768a;
	margin-top: 12px;
}
.case-stats-band {
	background:
		radial-gradient(1200px 260px at 12% -30%, rgba(84, 140, 255, 0.36), rgba(84, 140, 255, 0) 65%),
		linear-gradient(125deg, #10213f 0%, #1f3f76 45%, #173b6f 100%);
	padding: 34px 0 26px;
	position: relative;
	overflow: hidden;
}
.case-stats-band::after {
	content: '';
	position: absolute;
	inset: 0;
	background: linear-gradient(180deg, rgba(255, 255, 255, 0.08), rgba(255, 255, 255, 0));
	pointer-events: none;
}
.case-stat-grid {
	display: grid;
	grid-template-columns: repeat(4, minmax(0, 1fr));
	gap: 14px;
}
.case-stat-item {
	border: 1px solid rgba(177, 205, 255, 0.28);
	background: rgba(255, 255, 255, 0.08);
	backdrop-filter: blur(7px);
	padding: 20px 16px;
	border-radius: 14px;
	text-align: center;
	box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.22);
}
.case-stat-value {
	color: #f4f8ff;
	font-size: 2.1rem;
	font-weight: 800;
	line-height: 1;
	letter-spacing: -0.02em;
}
.case-stat-label {
	color: rgba(226, 237, 255, 0.92);
	font-size: 0.83rem;
	font-weight: 700;
	margin-top: 8px;
	text-transform: uppercase;
	letter-spacing: 0.05em;
}
.case-filter-panel {
	background:
		linear-gradient(155deg, rgba(255, 255, 255, 0.99), rgba(244, 249, 255, 0.99));
	border: 1px solid #d4e1f5;
	border-radius: 18px;
	padding: 16px;
	margin-bottom: 28px;
	box-shadow: 0 15px 34px rgba(22, 48, 91, 0.09);
	position: sticky;
	top: 90px;
	z-index: 12;
	align-self: flex-start;
}
.case-studies-section > .container {
	max-width: 1440px;
	padding-left: 16px;
	padding-right: 16px;
}
.case-studies-layout {
	align-items: flex-start;
}
.case-filter-column .case-filter-panel {
	margin-bottom: 0;
}
@media (min-width: 992px) {
	.case-filter-column .case-filter-toolbar {
		flex-direction: column;
		align-items: flex-start;
	}
	.case-filter-column .case-filter-list {
		display: grid;
		grid-template-columns: minmax(0, 1fr);
	}
	.case-filter-column .case-filter-chip {
		width: 100%;
		justify-content: flex-start;
		align-items: flex-start;
		white-space: normal;
		overflow-wrap: anywhere;
		line-height: 1.25;
	}
}
.case-filter-toolbar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 14px;
	padding-bottom: 12px;
	border-bottom: 1px solid #e2ebfa;
}
.case-filter-title {
	font-size: 1.04rem;
	font-weight: 800;
	color: #163365;
	margin: 0;
}
.case-filter-meta {
	display: inline-flex;
	align-items: center;
	gap: 10px;
	font-size: 0.83rem;
	font-weight: 700;
	color: #4a5f85;
}
.case-filter-count {
	padding: 6px 10px;
	border-radius: 999px;
	background: #edf4ff;
	border: 1px solid #d4e3fb;
}
.case-filter-reset {
	color: #1f4e96;
	text-decoration: none;
}
.case-filter-reset:hover {
	text-decoration: underline;
}
.case-filter-group {
	margin-bottom: 16px;
	display: block;
}
.case-filter-label {
	color: #1e3a6d;
	font-weight: 800;
	font-size: 0.77rem;
	text-transform: uppercase;
	letter-spacing: 0.1em;
	margin-bottom: 12px;
}
.case-filter-list {
	display: flex;
	flex-wrap: wrap;
	gap: 10px;
}
.case-filter-chip {
	border: 1px solid #c4d6f3;
	background: #ffffff;
	color: #26457d;
	padding: 10px 13px;
	font-size: 0.85rem;
	font-weight: 700;
	border-radius: 999px;
	line-height: 1.25;
	transition: all 0.2s ease;
	display: inline-flex;
	align-items: flex-start;
	white-space: normal;
	overflow-wrap: anywhere;
}
.case-filter-chip::before {
	content: none;
}
.case-filter-chip.active {
	background: linear-gradient(135deg, #2f5597 0%, #22447d 100%);
	border-color: #22447d;
	color: #fff;
	box-shadow: 0 8px 18px rgba(47, 85, 151, 0.3);
}
.case-filter-chip.active::before {
	content: none;
}
.case-filter-chip:hover {
	color: #18366b;
	border-color: #9eb8e7;
	background: #edf3ff;
	text-decoration: none;
	transform: translateY(-1px);
}
.case-filter-chip.active:hover {
	color: #fff;
	background: linear-gradient(135deg, #2f5597 0%, #22447d 100%);
}
#white-papers {
	scroll-margin-top: 110px;
}
.white-papers-section > .container {
	max-width: 1440px;
	padding-left: 16px;
	padding-right: 16px;
}
.resource-side-panel {
	background: #ffffff;
	border: 1px solid #dce7fb;
	border-radius: 14px;
	padding: 18px;
	box-shadow: 0 10px 22px rgba(24, 54, 107, 0.08);
	position: sticky;
	top: 90px;
	align-self: flex-start;
}
.resource-side-label {
	color: #2f5597;
	font-size: 0.78rem;
	font-weight: 800;
	letter-spacing: 0.1em;
	text-transform: uppercase;
	margin-bottom: 10px;
}
.resource-side-title {
	color: #163365;
	font-size: 1.18rem;
	font-weight: 800;
	line-height: 1.35;
	margin-bottom: 10px;
}
.resource-side-text {
	color: #4f6181;
	line-height: 1.6;
	margin-bottom: 18px;
}
.resource-topic-list {
	display: grid;
	gap: 10px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.resource-topic-list li {
	border: 1px solid #dce7fb;
	border-radius: 10px;
	color: #294a84;
	font-size: 0.9rem;
	font-weight: 700;
	padding: 10px 12px;
	background: #f7faff;
	line-height: 1.28;
	white-space: normal;
	overflow-wrap: anywhere;
}
.resource-topic-list li a {
	display: block;
	color: inherit;
	text-decoration: none;
}
.resource-topic-list li a.case-filter-chip {
	padding: 0;
	border: 0;
	background: transparent;
	box-shadow: none;
	width: 100%;
	justify-content: flex-start;
	color: inherit;
}
.resource-topic-list li a.case-filter-chip::before {
	content: none;
}
.resource-topic-list li.active {
	background: linear-gradient(135deg, #2f5597 0%, #22447d 100%);
	border-color: #22447d;
	color: #ffffff;
	box-shadow: 0 8px 18px rgba(47, 85, 151, 0.25);
}
.resource-topic-list li:hover {
	border-color: #9eb8e7;
	background: #edf3ff;
}
.resource-topic-list li.active:hover {
	background: linear-gradient(135deg, #2f5597 0%, #22447d 100%);
}
.resource-filter-actions {
	margin-top: 12px;
}
.filter-empty-state {
	display: none;
	border: 1px dashed #c8d8f3;
	background: #f7faff;
	color: #2f4f85;
	border-radius: 12px;
	padding: 18px 16px;
	font-weight: 600;
	line-height: 1.45;
}

.case-study-card,
.white-paper-card {
	border-radius: 14px;
	border: 1px solid #dce7fb;
	background: #fff;
	box-shadow: 0 10px 22px rgba(24, 54, 107, 0.08);
	overflow: hidden;
	transition: transform .25s ease, box-shadow .25s ease;
}
.case-study-card:hover,
.white-paper-card:hover {
	transform: translateY(-6px);
	box-shadow: 0 20px 34px rgba(24, 54, 107, 0.16);
}

.card-image-wrapper {
    position: relative;
    height: 250px;
    overflow: hidden;
}

.card-image {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}
.card-content {
	padding: 18px;
	display: flex;
	flex-direction: column;
	height: 100%;
}
.card-title {
	font-size: 0.96rem;
	line-height: 1.38;
	font-weight: 800;
	margin: 0 0 10px;
	white-space: normal;
	overflow-wrap: anywhere;
}
.card-description {
	color: #4f6181;
	font-size: 0.94rem;
	line-height: 1.55;
	min-height: 4.65em;
	flex: 1 1 auto;
}
.card-footer {
	padding-top: 12px;
	border-top: 1px solid #e8eefb;
	margin-top: auto;
}
.read-more-btn {
	border-radius: 10px;
	font-weight: 800;
	background: linear-gradient(135deg, #2f5597 0%, #23457f 100%);
}
.lead-form .field-label {
	display: block;
	font-size: 0.9rem;
	font-weight: 700;
	color: #294a84;
	margin-bottom: 8px;
}
.lead-form .form-group {
	margin-bottom: 16px;
}
.lead-form .lead-field,
.lead-form textarea.lead-field,
.lead-form select.lead-field {
	width: 100%;
	border: 1px solid #c9d8f3;
	background: #f7faff;
	border-radius: 12px;
	height: 50px;
	padding: 0 14px;
	color: #1e3357;
	font-size: 0.95rem;
	transition: all .2s ease;
}
.lead-form textarea.lead-field {
	min-height: 130px;
	height: auto;
	padding: 12px 14px;
	resize: vertical;
}
.lead-form .lead-field:focus {
	outline: none;
	border-color: #2f5597;
	box-shadow: 0 0 0 4px rgba(47, 85, 151, 0.13);
	background: #fff;
}
.lead-form .submit-btn-wrap .btn {
	border-radius: 12px;
	padding: 12px 22px;
	font-weight: 700;
	min-width: 180px;
}
.case-download-modal {
	display: none;
	position: fixed;
	inset: 0;
	z-index: 9999;
	background: rgba(10, 21, 45, 0.62);
	padding: 24px 12px;
	overflow-y: auto;
}
.case-download-modal.is-open {
	display: block;
}
.case-download-modal-dialog {
	max-width: 880px;
	margin: 24px auto;
}
.case-download-modal .case-lead-card {
	margin: 0;
	position: relative;
}
.case-modal-close {
	position: absolute;
	top: 14px;
	right: 14px;
	width: 34px;
	height: 34px;
	border: 0;
	border-radius: 50%;
	background: #eef3ff;
	color: #1e3a6d;
	font-size: 1.1rem;
	font-weight: 700;
	line-height: 1;
	cursor: pointer;
}
.case-modal-selected {
	display: inline-block;
	margin: 8px 0 20px;
	padding: 8px 12px;
	background: #edf3ff;
	border: 1px solid #d8e5ff;
	border-radius: 999px;
	color: #25447a;
	font-size: 0.85rem;
	font-weight: 700;
}
.case-toast-stack {
	position: fixed;
	top: 18px;
	right: 18px;
	z-index: 10020;
	display: flex;
	flex-direction: column;
	gap: 10px;
	max-width: 360px;
}
.case-toast {
	padding: 12px 14px;
	border-radius: 12px;
	font-size: 0.92rem;
	font-weight: 600;
	box-shadow: 0 12px 30px rgba(18, 40, 77, 0.22);
	animation: caseToastIn .25s ease;
}
.case-toast-success {
	background: #e9f9ef;
	border: 1px solid #98ddb0;
	color: #1f6b39;
}
.case-toast-error {
	background: #fff2f2;
	border: 1px solid #f0b2b2;
	color: #942c2c;
}
@keyframes caseToastIn {
	from {
		opacity: 0;
		transform: translateY(-6px);
	}
	to {
		opacity: 1;
		transform: translateY(0);
	}
}
@media (max-width: 767px) {
	.case-lead-card {
		padding: 22px 16px;
	}
	.case-lead-title {
		font-size: 1.45rem;
	}
	.case-toast-stack {
		left: 12px;
		right: 12px;
		max-width: none;
	}
	.case-stat-grid {
		grid-template-columns: repeat(2, minmax(0, 1fr));
	}
	.case-stats-band {
		padding-bottom: 16px;
	}
	.case-stat-value {
		font-size: 1.65rem;
	}
	.case-filter-panel {
		padding: 16px;
		border-radius: 14px;
		top: 74px;
		position: static;
		width: 100%;
		margin-left: 0;
		margin-right: 0;
	}
	.case-studies-section > .container {
		padding-left: 14px;
		padding-right: 14px;
	}
	.case-filter-toolbar {
		flex-direction: column;
		align-items: flex-start;
	}
	.case-filter-list {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: 8px;
	}
	.case-filter-chip {
		padding: 10px 11px;
		font-size: 0.8rem;
		width: 100%;
		justify-content: flex-start;
		white-space: normal;
		line-height: 1.25;
	}
	.resource-side-panel {
		position: static;
		margin-bottom: 22px;
	}
}
@media (max-width: 479px) {
	.case-filter-list {
		grid-template-columns: minmax(0, 1fr);
	}
}
</style>
@endpush

@section('content')

@if($errors->has('access'))
<div class="container" style="padding-top:24px">
    <div class="alert alert-danger" role="alert">
        <strong>Unable to download your resource.</strong>
        {{ $errors->first('access') }}
    </div>
</div>
@endif

<!-- Breadcrumbs -->
<div class="breadcrumbs overlay">
	<div class="container">
		<div class="bread-inner">
			<div class="row">
				<div class="col-12">
					<h2>Case Studies & Resources</h2>
					<ul class="bread-list">
						<li><a href="{{ route('home') }}">Home</a></li>
						<li><i class="icofont-simple-right"></i></li>
						<li class="active">Case Studies</li>
					</ul>
				</div>
			</div>
		</div>
	</div>
</div>
<!-- End Breadcrumbs -->

@php($activeFilterCount = ($selectedIndustry !== '' ? 1 : 0) + ($selectedTopic !== '' ? 1 : 0))
@php($csStats = array_filter([
	'Case studies' => (int) ($libraryStats['case_studies'] ?? $caseStudies->count()),
	'White papers' => (int) ($libraryStats['white_papers'] ?? $whitePapers->count()),
	'Industries' => (int) ($libraryStats['industries'] ?? 0),
	'Technologies' => (int) ($libraryStats['technologies'] ?? 0),
]))

<!-- Intro -->
<section class="csx-intro">
	<div class="container">
		<div class="csx-intro-grid {{ count($csStats) > 0 ? '' : 'csx-intro-grid--single' }}">
			<div class="csx-intro-copy">
				<span class="csx-eyebrow">Customer results</span>
				<h1 class="csx-intro-title">Real outcomes from Microsoft data, AI and automation projects</h1>
				<p class="csx-intro-text">Explore how organisations across healthcare, energy, government, legal services and more worked with Armely to modernise their data, automate workflows and report with confidence.</p>
				<div class="csx-intro-links">
					<a href="#case-studies" class="csx-jump csx-jump-primary">Browse case studies <i class="fa fa-arrow-down"></i></a>
					<a href="#white-papers" class="csx-jump">White papers</a>
					<a href="{{ route('contact') }}" class="csx-jump csx-jump-ghost">Talk to an expert <i class="fa fa-arrow-right"></i></a>
				</div>
			</div>
			@if(count($csStats) > 0)
			<div class="csx-intro-stats" aria-label="Library at a glance">
				@foreach($csStats as $csLabel => $csValue)
				<div class="csx-stat"><span class="csx-stat-value">{{ $csValue }}</span><span class="csx-stat-label">{{ $csLabel }}</span></div>
				@endforeach
			</div>
			@endif
		</div>
	</div>
</section>

<!-- Case Studies Section -->
<section class="case-studies-section" id="case-studies">
<div class="container">
	<div class="row case-studies-layout justify-content-center">
		<div class="col-12 col-lg-3 col-xl-3 mb-4 mb-lg-0 case-filter-column">
			<div class="case-filter-panel">
				<div class="case-filter-toolbar">
					<h3 class="case-filter-title">Find Relevant Stories Faster</h3>
					<div class="case-filter-meta">
						<span id="caseFilterCount" class="case-filter-count">{{ $activeFilterCount }} active {{ $activeFilterCount === 1 ? 'filter' : 'filters' }}</span>
						<a id="caseFilterReset" class="case-filter-reset" href="{{ route('case-studies.index') }}">Clear all</a>
					</div>
				</div>
				<div class="case-filter-group" data-filter-panel="technology">
					<div class="case-filter-label">Technology</div>
					<div class="case-filter-list">
						<a class="case-filter-chip {{ $selectedTopic === '' ? 'active' : '' }}" data-filter-scope="case" data-filter-group="topic" data-filter-value="" href="{{ route('case-studies.index', array_filter(['industry' => $selectedIndustry, 'white_topic' => $selectedWhiteTopic])) }}">All technologies</a>
						@foreach(($caseTopicFilters ?? $topicFilters) as $key => $label)
							<a class="case-filter-chip {{ $selectedTopic === $key ? 'active' : '' }}" data-filter-scope="case" data-filter-group="topic" data-filter-value="{{ $key }}" href="{{ route('case-studies.index', array_filter(['industry' => $selectedIndustry, 'case_topic' => $key, 'white_topic' => $selectedWhiteTopic])) }}"><span class="csx-chip-label" title="{{ $label }}">{{ $label }}</span>@if(isset($filterCounts['case_topics'][$key]))<span class="csx-chip-count">{{ $filterCounts['case_topics'][$key] }}</span>@endif</a>
						@endforeach
					</div>
				</div>
				<div class="case-filter-group mb-0" data-filter-panel="industry">
					<div class="case-filter-label">Category</div>
					<div class="case-filter-list">
						<a class="case-filter-chip {{ $selectedIndustry === '' ? 'active' : '' }}" data-filter-scope="case" data-filter-group="industry" data-filter-value="" href="{{ route('case-studies.index', array_filter(['case_topic' => $selectedTopic, 'white_topic' => $selectedWhiteTopic])) }}">All categories</a>
						@foreach(($caseIndustryFilters ?? $industryFilters) as $key => $label)
							<a class="case-filter-chip {{ $selectedIndustry === $key ? 'active' : '' }}" data-filter-scope="case" data-filter-group="industry" data-filter-value="{{ $key }}" href="{{ route('case-studies.index', array_filter(['industry' => $key, 'case_topic' => $selectedTopic, 'white_topic' => $selectedWhiteTopic])) }}"><span class="csx-chip-label" title="{{ $label }}">{{ $label }}</span>@if(isset($filterCounts['case_industries'][$key]))<span class="csx-chip-count">{{ $filterCounts['case_industries'][$key] }}</span>@endif</a>
						@endforeach
					</div>
				</div>
			</div>
		</div>
		<div class="col-12 col-lg-9 col-xl-9">
			<div class="csx-results-head">
				<div>
					<h2 class="csx-results-title">Case studies</h2>
					<p class="csx-results-count">
						{{ $caseStudies->count() }} {{ $caseStudies->count() === 1 ? 'story' : 'stories' }}
						@if($activeFilterCount > 0) match your filters @else across every industry and technology @endif
					</p>
				</div>
				@if($activeFilterCount > 0)
				<div class="csx-active-filters">
					@if($selectedTopic !== '' && isset($topicFilters[$selectedTopic]))
						<a class="csx-active-chip" href="{{ route('case-studies.index', array_filter(['industry' => $selectedIndustry, 'white_topic' => $selectedWhiteTopic])) }}" aria-label="Remove {{ $topicFilters[$selectedTopic] }} filter">{{ $topicFilters[$selectedTopic] }} <span aria-hidden="true">&times;</span></a>
					@endif
					@if($selectedIndustry !== '' && isset($industryFilters[$selectedIndustry]))
						<a class="csx-active-chip" href="{{ route('case-studies.index', array_filter(['case_topic' => $selectedTopic, 'white_topic' => $selectedWhiteTopic])) }}" aria-label="Remove {{ $industryFilters[$selectedIndustry] }} filter">{{ $industryFilters[$selectedIndustry] }} <span aria-hidden="true">&times;</span></a>
					@endif
				</div>
				@endif
			</div>
			<div class="row">
		@forelse($caseStudies as $caseStudy)
			@php($caseStudyTitle = trim((string) ($caseStudy->title ?? '')))
			@php($caseStudyDisplayTitle = $caseStudyTitle !== '' ? $caseStudyTitle : (string) ($caseStudy->category ?? 'Case Study'))
			@php($caseStudyTagLabel = trim((string) ($caseStudy->technology_label ?? 'Microsoft Platform')))
			@php($caseStudyCategoryLabel = trim((string) ($caseStudy->category ?? '')))
			@php($caseStudyOutcomeLabel = trim((string) ($caseStudy->outcome_tag ?? '')))
			<div class="col-12 col-md-6 col-lg-4 mb-4 js-case-card" data-industry="{{ $caseStudy->industry_filter ?? '' }}" data-topics="{{ implode(',', $caseStudy->technology_filters ?? []) }}">
				<div class="case-study-card cs-card">
					<div class="cs-card-body">
						<div class="cs-card-tags">
							@if($caseStudyCategoryLabel !== '')
								<span class="cs-tag cs-tag-ind" title="{{ $caseStudyCategoryLabel }}">{{ $caseStudyCategoryLabel }}</span>
							@endif
							@if($caseStudyTagLabel !== '')
								<span class="cs-tag cs-tag-tech" title="{{ $caseStudyTagLabel }}">{{ $caseStudyTagLabel }}</span>
							@endif
						</div>
						<h5 class="cs-card-title" title="{{ $caseStudyDisplayTitle }}">{{ $caseStudyDisplayTitle }}</h5>
						<p class="cs-card-problem">{{ $caseStudy->preview ?? '' }}</p>
						@if($caseStudyOutcomeLabel !== '')
							<div class="cs-outcomes">
								<span class="cs-outcome" title="{{ $caseStudyOutcomeLabel }}">{{ $caseStudyOutcomeLabel }}</span>
							</div>
						@endif
					</div>
					<div class="cs-card-footer">
						<div class="cs-card-ctas">
							<a class="read-more-btn cs-btn-full text-light case-study-gated-link"
							   href="{{ route('case-studies.show', $caseStudy->slug) }}"
							   data-case-study-id="{{ $caseStudy->id }}"
							   data-resource-title="{{ $caseStudyDisplayTitle }}">
								Full case study <i class="fa fa-arrow-right"></i>
							</a>
						</div>
					</div>
				</div>
			</div>
		@empty
			<div class="col-12 text-center text-muted py-5">
				<p>No case studies available at this time.</p>
			</div>
		@endforelse
			</div>

			<div id="caseFilterEmptyState" class="filter-empty-state mt-2" role="status" aria-live="polite" @if($caseStudies->isEmpty() && $activeFilterCount > 0) style="display:block;" @endif>
				No case studies match the selected filters. Try another Category or Technology.
			</div>

		</div>
	</div>
</div>
</section>

@if(session('status'))
	<section class="case-lead-section" id="resource-request-form">
		<div class="container col-12 col-lg-9 col-md-11 col-sm-12">
			<div class="alert alert-success" style="display:none;">{{ session('status') }}</div>
		</div>
	</section>
@endif

<div id="caseToastStack" class="case-toast-stack" aria-live="polite" aria-atomic="true"></div>

<!-- Case Study Lead Modal -->
<div id="caseStudyLeadModal" class="case-download-modal" aria-hidden="true" role="dialog" aria-labelledby="caseStudyModalTitle">
	<div class="case-download-modal-dialog">
		<div class="case-lead-card">
			<button type="button" class="case-modal-close" id="caseModalCloseBtn" aria-label="Close">&times;</button>
			<h2 class="case-lead-title" id="caseStudyModalTitle">Request Secure Download Link</h2>
			<p class="case-lead-subtitle">Complete this form and we will email a secure link that expires in 24 hours.</p>
			<div class="case-modal-selected" id="selectedCaseStudyLabel">Selected: Case Study</div>

			<form class="form lead-form" method="post" action="{{ route('case-studies.lead.submit') }}">
				@csrf
				<input type="hidden" name="interest" value="case-studies">
				<input type="hidden" name="white_paper_id" id="whitePaperId" value="">
				<input type="hidden" name="case_study_id" id="caseStudyId" value="">
				<input type="hidden" name="requested_resource" id="caseStudyRequestedResource" value="">
				<input style="display:none;" type="text" name="website" class="honeypot">

				<div class="row">
					<div class="col-lg-6">
						<label class="field-label text-start">First name *</label>
						<div class="form-group">
							<input class="lead-field" type="text" name="name" placeholder="First name" required>
						</div>
					</div>
					<div class="col-lg-6">
						<label class="field-label text-start">Work email *</label>
						<div class="form-group">
							<input class="lead-field" type="email" name="email" placeholder="Work email" required>
						</div>
					</div>
					<div class="col-lg-6">
						<label class="field-label text-start">Company</label>
						<div class="form-group">
							<input class="lead-field" type="text" name="organization" placeholder="Company">
						</div>
					</div>
					<div class="col-lg-6">
						<label class="field-label text-start">Job title</label>
						<div class="form-group">
							<select class="lead-field" name="job_title">
								<option value="">Select job title</option>
								<option>Executive leader</option>
								<option>Technology leader</option>
								<option>Data leader</option>
								<option>Operations leader</option>
								<option>Practitioner or analyst</option>
							</select>
						</div>
					</div>
					<div class="col-lg-12">
						<label class="field-label text-start">Additional notes</label>
						<div class="form-group">
							<textarea class="lead-field" name="message" placeholder="Tell us what topics or industries you want to explore"></textarea>
						</div>
					</div>
					<div class="col-lg-12">
						<div class="form-group">
							@if(!empty($recaptchaSiteKey ?? config('services.recaptcha.site_key')))
								<div class="g-recaptcha" data-sitekey="{{ $recaptchaSiteKey ?? config('services.recaptcha.site_key') }}"></div>
							@else
								<div class="alert alert-warning">reCAPTCHA is not configured. Please set <strong>CAPTURE_SITE_KEY</strong>.</div>
							@endif
						</div>
					</div>
					<div class="col-md-5 col-sm-8">
						<div class="form-group login-btn submit-btn-wrap">
							<button class="btn default-background" id="resourceSubmitBtn" type="submit">Submit & Email Download Link</button>
						</div>
					</div>
				</div>
				<p class="case-lead-note">By submitting this form, you agree to be contacted by Armely about relevant resources.</p>
			</form>
		</div>
	</div>
</div>

<!-- White Papers Section -->
<section id="white-papers" class="white-papers-section">
<div class="container">
	<div class="row case-studies-layout justify-content-center">
		<div class="col-12 col-lg-3 col-xl-3 mb-4 mb-lg-0">
			<aside class="resource-side-panel">
				<div class="resource-side-label">White Papers</div>
				<h2 class="resource-side-title">Microsoft platform guidance for leaders</h2>
				<p class="resource-side-text">In-depth resources for teams planning data, AI, governance, and Copilot initiatives.</p>
				<ul class="resource-topic-list">
					<li class="{{ $selectedWhiteTopic === '' ? 'active' : '' }}">
						<a class="case-filter-chip js-filter-chip {{ $selectedWhiteTopic === '' ? 'active' : '' }}" data-filter-scope="white" data-filter-group="topic" data-filter-value="" href="{{ route('case-studies.index', array_filter(['industry' => $selectedIndustry, 'case_topic' => $selectedTopic])) }}#white-papers">All topics</a>
					</li>
					@foreach(($whiteTopicFilters ?? $topicFilters) as $key => $label)
						<li class="{{ $selectedWhiteTopic === $key ? 'active' : '' }}">
							<a class="case-filter-chip js-filter-chip {{ $selectedWhiteTopic === $key ? 'active' : '' }}" data-filter-scope="white" data-filter-group="topic" data-filter-value="{{ $key }}" href="{{ route('case-studies.index', array_filter(['industry' => $selectedIndustry, 'case_topic' => $selectedTopic, 'white_topic' => $key])) }}#white-papers"><span class="csx-chip-label" title="{{ $label }}">{{ $label }}</span>@if(isset($filterCounts['white_topics'][$key]))<span class="csx-chip-count">{{ $filterCounts['white_topics'][$key] }}</span>@endif</a>
						</li>
					@endforeach
				</ul>
				<div class="resource-filter-actions">
					<a id="whiteFilterReset" class="case-filter-reset" href="{{ route('case-studies.index', array_filter(['industry' => $selectedIndustry, 'case_topic' => $selectedTopic])) }}#white-papers">Clear white paper filters</a>
				</div>
			</aside>
		</div>
		<div class="col-12 col-lg-9 col-xl-9">
			<div class="csx-results-head">
				<div>
					<h2 class="csx-results-title">White papers</h2>
					<p class="csx-results-count">{{ $whitePapers->count() }} in-depth {{ $whitePapers->count() === 1 ? 'guide' : 'guides' }} for planning data, AI and Copilot initiatives</p>
				</div>
			</div>
			<div class="row">
			@forelse($whitePapers as $paper)
				@php($whitePaperFullTitle = trim((string) ($paper->title ?? 'White Paper')))
				@php($whitePaperPlainPreview = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($paper->preview ?? '')))))
				@php($whitePaperFilterText = strtolower(trim($whitePaperFullTitle . ' ' . $whitePaperPlainPreview)))
				<div class="col-12 col-md-6 col-lg-4 mb-4 js-white-paper-card" data-filter-text="{{ $whitePaperFilterText }}">
					<div class="white-paper-card cs-card">
						<div class="card-content cs-card-body">
							<div class="cs-card-tags">
								<span class="cs-tag cs-tag-ind">White Paper</span>
							</div>
							<h5 class="card-title cs-card-title" title="{{ $whitePaperFullTitle }}">{{ $whitePaperFullTitle }}</h5>
							<p class="card-description cs-card-problem">{{ $paper->preview ?? '' }}</p>
							<div class="cs-card-footer">
								<div class="cs-card-ctas">
								<a class="read-more-btn cs-btn-full text-light white-paper-gated-link"
								   href="{{ route('white-papers.view', $paper->slug) }}"
								   data-white-paper-id="{{ $paper->id }}"
								   data-resource-type="white-paper"
								   data-resource-title="{{ $whitePaperFullTitle }}">
										View Resource <i class="fa fa-arrow-right"></i>
									</a>
								</div>
							</div>
						</div>
					</div>
				</div>
			@empty
				<div class="col-12 text-center text-muted py-5">
					<p>No white papers available at this time.</p>
				</div>
			@endforelse
			</div>

			<div id="whitePaperFilterEmptyState" class="filter-empty-state mt-2" role="status" aria-live="polite" @if($whitePapers->isEmpty() && $selectedWhiteTopic !== '') style="display:block;" @endif>
				No white papers match the selected filters. Try another topic or clear filters.
			</div>

		</div>
	</div>
</div>
</section>

<!-- Closing CTA -->
<section class="csx-cta">
	<div class="container">
		<div class="csx-cta-inner">
			<div>
				<h2 class="csx-cta-title">Facing a similar challenge?</h2>
				<p class="csx-cta-text">Tell us where you are today and we will share how comparable organisations got to results.</p>
			</div>
			<a href="{{ route('contact') }}" class="csx-cta-btn">Talk to an expert <i class="fa fa-arrow-right"></i></a>
		</div>
	</div>
</section>

<script src="https://www.google.com/recaptcha/api.js" async defer></script>
<script>
(function () {
	// Long filter lists: show the first few chips and tuck the rest behind a toggle.
	var VISIBLE = 7;
	document.querySelectorAll('.case-filter-column .case-filter-list, .resource-topic-list').forEach(function (list) {
		var items = Array.prototype.slice.call(list.children);
		if (items.length <= VISIBLE + 1) {
			return;
		}
		var hidden = items.slice(VISIBLE).filter(function (item) {
			var isActive = item.classList.contains('active') || !!item.querySelector('.active');
			return !isActive;
		});
		if (!hidden.length) {
			return;
		}
		hidden.forEach(function (item) { item.classList.add('csx-chip-extra'); });
		list.classList.add('csx-collapsed');

		var toggle = document.createElement('button');
		toggle.type = 'button';
		toggle.className = 'csx-more-toggle';
		toggle.setAttribute('aria-expanded', 'false');
		var label = function () {
			var open = !list.classList.contains('csx-collapsed');
			toggle.textContent = open ? 'Show fewer' : 'Show ' + hidden.length + ' more';
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		};
		toggle.addEventListener('click', function () {
			list.classList.toggle('csx-collapsed');
			label();
		});
		label();
		list.parentNode.insertBefore(toggle, list.nextSibling);
	});
})();

(function () {
	// Card grids: show the first 6 (two rows of 3), reveal the rest on demand.
	var VISIBLE = 6;
	[
		{ selector: '.js-case-card', noun: 'case studies', after: '#caseFilterEmptyState' },
		{ selector: '.js-white-paper-card', noun: 'white papers', after: '#whitePaperFilterEmptyState' }
	].forEach(function (grid) {
		var cards = Array.prototype.slice.call(document.querySelectorAll(grid.selector));
		if (cards.length <= VISIBLE) {
			return;
		}
		var extra = cards.slice(VISIBLE);
		extra.forEach(function (card) { card.classList.add('csx-card-extra', 'is-hidden'); });

		var wrap = document.createElement('div');
		wrap.className = 'csx-show-more-wrap';
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'csx-show-more';
		btn.setAttribute('aria-expanded', 'false');
		var label = function (open) {
			btn.innerHTML = open
				? 'Show fewer ' + grid.noun + ' <i class="fa fa-chevron-up" aria-hidden="true"></i>'
				: 'Show ' + extra.length + ' more ' + grid.noun + ' <i class="fa fa-chevron-down" aria-hidden="true"></i>';
			btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		};
		label(false);
		btn.addEventListener('click', function () {
			var open = btn.getAttribute('aria-expanded') !== 'true';
			extra.forEach(function (card) { card.classList.toggle('is-hidden', !open); });
			label(open);
			if (!open) {
				cards[0].closest('section').scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
			// Re-run the row height equaliser for the newly visible cards.
			window.dispatchEvent(new Event('resize'));
		});
		wrap.appendChild(btn);

		var row = cards[0].parentNode;
		row.parentNode.insertBefore(wrap, row.nextSibling);
	});
})();
</script>
<script>
(function () {
	function groupCardsByRow(cards) {
		var rows = [];

		cards.forEach(function (card) {
			if (!card || card.offsetParent === null) {
				return;
			}

			var top = Math.round(card.getBoundingClientRect().top + window.scrollY);
			var row = null;

			for (var i = 0; i < rows.length; i++) {
				if (Math.abs(rows[i].top - top) <= 8) {
					row = rows[i];
					break;
				}
			}

			if (!row) {
				row = { top: top, cards: [] };
				rows.push(row);
			}

			row.cards.push(card);
		});

		return rows;
	}

	function equalizeCardRows(selector) {
		var cards = Array.prototype.slice.call(document.querySelectorAll(selector));
		if (!cards.length) {
			return;
		}

		cards.forEach(function (card) {
			card.style.height = '';

			var title = card.querySelector('.card-title');
			if (title) {
				title.style.minHeight = '';
			}
		});

		var rows = groupCardsByRow(cards);

		rows.forEach(function (row) {
			var maxCardHeight = 0;
			var maxTitleHeight = 0;

			row.cards.forEach(function (card) {
				var title = card.querySelector('.card-title');
				var cardHeight = card.getBoundingClientRect().height;
				if (cardHeight > maxCardHeight) {
					maxCardHeight = cardHeight;
				}

				if (title) {
					var titleHeight = title.getBoundingClientRect().height;
					if (titleHeight > maxTitleHeight) {
						maxTitleHeight = titleHeight;
					}
				}
			});

			row.cards.forEach(function (card) {
				card.style.height = maxCardHeight + 'px';

				var title = card.querySelector('.card-title');
				if (title) {
					title.style.minHeight = maxTitleHeight + 'px';
				}
			});
		});
	}

	function refreshCardHeights() {
		equalizeCardRows('.case-studies-section .case-study-card');
		equalizeCardRows('.white-papers-section .white-paper-card');
	}

	function removeSectionTitles(root) {
		(root || document).querySelectorAll('.case-studies-section [title], .white-papers-section [title]').forEach(function (el) {
			el.removeAttribute('title');
		});
	}

	var sectionTitleObserversReady = false;
	function watchSectionTitles() {
		if (sectionTitleObserversReady) {
			return;
		}

		var sections = document.querySelectorAll('.case-studies-section, .white-papers-section');
		if (!window.MutationObserver || !sections.length) {
			return;
		}

		sectionTitleObserversReady = true;
		sections.forEach(function (section) {
			var observer = new MutationObserver(function () {
				removeSectionTitles(section);
			});

			observer.observe(section, {
				attributes: true,
				attributeFilter: ['title'],
				childList: true,
				subtree: true
			});
		});
	}

	var refreshTimer = null;
	function scheduleRefreshCardHeights() {
		if (refreshTimer) {
			window.clearTimeout(refreshTimer);
		}

		refreshTimer = window.setTimeout(function () {
			removeSectionTitles();
			watchSectionTitles();
			window.requestAnimationFrame(function () {
				window.requestAnimationFrame(refreshCardHeights);
			});
		}, 80);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', scheduleRefreshCardHeights);
	} else {
		scheduleRefreshCardHeights();
	}

	window.addEventListener('load', scheduleRefreshCardHeights);
	window.addEventListener('resize', scheduleRefreshCardHeights);

	if (document.fonts && document.fonts.ready) {
		document.fonts.ready.then(scheduleRefreshCardHeights).catch(function () {});
	}
})();

(function () {
	var modal = document.getElementById('caseStudyLeadModal');
	if (!modal) {
		return;
	}

	var label = document.getElementById('selectedCaseStudyLabel');
	var caseStudyIdInput = document.getElementById('caseStudyId');
	var whitePaperIdInput = document.getElementById('whitePaperId');
	var hiddenResource = document.getElementById('caseStudyRequestedResource');
	var interestInput = document.querySelector('input[name="interest"]');
	var submitBtn = document.getElementById('resourceSubmitBtn');
	var closeBtn = document.getElementById('caseModalCloseBtn');
	var toastStack = document.getElementById('caseToastStack');
	var leadForm = modal.querySelector('form.lead-form');
	var originalBtnText = submitBtn ? submitBtn.textContent : 'Submit & Email Download Link';

	function showToast(message, type) {
		if (!toastStack || !message) {
			return;
		}

		var toast = document.createElement('div');
		toast.className = 'case-toast ' + (type === 'error' ? 'case-toast-error' : 'case-toast-success');
		toast.textContent = message;
		toastStack.appendChild(toast);

		window.setTimeout(function () {
			if (toast.parentNode) {
				toast.parentNode.removeChild(toast);
			}
		}, 5200);
	}

	function openModal(resourceType, resourceId, resourceTitle) {
		if (!resourceId) {
			return;
		}

		caseStudyIdInput.value = '';
		whitePaperIdInput.value = '';

		if (resourceType === 'white-paper') {
			whitePaperIdInput.value = resourceId;
			interestInput.value = 'white-papers';
			submitBtn.textContent = 'Submit & Email White Paper Link';
		} else {
			caseStudyIdInput.value = resourceId;
			interestInput.value = 'case-studies';
			submitBtn.textContent = 'Submit & Email Case Study Link';
		}

		hiddenResource.value = resourceTitle || 'Resource';
		label.textContent = 'Selected: ' + (resourceTitle || 'Resource');
		modal.classList.add('is-open');
		modal.setAttribute('aria-hidden', 'false');
		document.body.style.overflow = 'hidden';
	}

	function closeModal() {
		modal.classList.remove('is-open');
		modal.setAttribute('aria-hidden', 'true');
		document.body.style.overflow = '';
	}

	function setSubmitting(isSubmitting) {
		if (!submitBtn) {
			return;
		}
		submitBtn.disabled = isSubmitting;
		submitBtn.textContent = isSubmitting ? 'Submitting...' : originalBtnText;
	}

	document.querySelectorAll('.case-study-gated-link').forEach(function (link) {
		link.removeAttribute('data-case-study-id');
		link.removeAttribute('data-resource-title');
	});

	if (closeBtn) {
		closeBtn.addEventListener('click', closeModal);
	}

	if (leadForm) {
		leadForm.addEventListener('submit', function (event) {
			event.preventDefault();
			setSubmitting(true);

			var formData = new FormData(leadForm);
			fetch(leadForm.action, {
				method: 'POST',
				headers: {
					'Accept': 'application/json',
					'X-Requested-With': 'XMLHttpRequest'
				},
				body: formData,
				credentials: 'same-origin'
			})
				.then(function (response) {
					return response.json().catch(function () {
						return {};
					}).then(function (json) {
						return { ok: response.ok, status: response.status, json: json };
					});
				})
				.then(function (result) {
					if (!result.ok) {
						if (result.status === 422 && result.json && result.json.errors) {
							var firstField = Object.keys(result.json.errors)[0];
							var firstMessage = firstField && result.json.errors[firstField] && result.json.errors[firstField][0]
								? result.json.errors[firstField][0]
								: 'Please check the form fields and try again.';
							showToast(firstMessage, 'error');
						} else {
							showToast('Unable to submit right now. Please try again.', 'error');
						}
						return;
					}

					showToast((result.json && result.json.message) || 'Download link sent successfully.', 'success');
					leadForm.reset();
					if (window.grecaptcha && typeof window.grecaptcha.reset === 'function') {
						window.grecaptcha.reset();
					}
					closeModal();
				})
				.catch(function () {
					showToast('Network issue. Please try again.', 'error');
				})
				.finally(function () {
					setSubmitting(false);
				});
		});
	}

	modal.addEventListener('click', function (event) {
		if (event.target === modal) {
			closeModal();
		}
	});

	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape' && modal.classList.contains('is-open')) {
			closeModal();
		}
	});
})();

(function () {
	var caseFilterChips = Array.prototype.slice.call(document.querySelectorAll('.case-filter-chip[data-filter-scope="case"][data-filter-group]'));
	var whiteFilterChips = Array.prototype.slice.call(document.querySelectorAll('.case-filter-chip[data-filter-scope="white"][data-filter-group]'));
	if (!caseFilterChips.length && !whiteFilterChips.length) {
		return;
	}

	// Filters are resolved on the server so matches include records from every paginated page.
	return;

	var caseCards = Array.prototype.slice.call(document.querySelectorAll('.js-case-card'));
	var whitePaperCards = Array.prototype.slice.call(document.querySelectorAll('.js-white-paper-card'));
	var caseFilterCount = document.getElementById('caseFilterCount');
	var resetLink = document.getElementById('caseFilterReset');
	var whiteResetLink = document.getElementById('whiteFilterReset');
	var caseEmptyState = document.getElementById('caseFilterEmptyState');
	var whiteEmptyState = document.getElementById('whitePaperFilterEmptyState');

	var url = new URL(window.location.href);
	var selectedCase = {
		industry: url.searchParams.get('case_industry') || url.searchParams.get('industry') || @json((string) $selectedIndustry),
		topic: url.searchParams.get('case_topic') || url.searchParams.get('topic') || @json((string) $selectedTopic)
	};
	var selectedWhite = {
		topic: url.searchParams.get('white_topic') || @json((string) $selectedTopic)
	};

	var topicTermsByKey = {
		'fabric-data': ['fabric', 'power bi', 'data', 'analytics', 'warehouse', 'lakehouse'],
		'power-platform': ['power platform', 'power apps', 'power automate', 'power pages'],
		'ai-cognitive-services': ['ai', 'copilot', 'cognitive', 'agent'],
		'sharepoint-collaboration': ['sharepoint', 'teams', 'collaboration', 'intranet']
	};

	var industryTermsByKey = {
		healthcare: ['health', 'healthcare', 'swope', 'unmc', 'patient', 'medical'],
		'energy-oil-gas': ['energy', 'oil', 'gas', 'utility', 'utilities', 'sage', 'butte'],
		'state-local-government': ['government', 'public sector', 'state', 'city', 'county', 'agency', 'municipal', 'plano'],
		'legal-social-services': ['legal', 'social services', 'social service', 'nonprofit', 'community'],
		'transportation-logistics': ['transportation', 'logistics', 'supply chain', 'fleet', 'shipping', 'freight', 'mhc'],
		'agriculture-cannabis': ['agriculture', 'agri', 'farming', 'farm', 'cannabis', 'cultivation']
	};

	function normalizeIndustryKey(value) {
		var key = String(value || '').toLowerCase().trim();
		if (!key) {
			return '';
		}

		var map = {
			'state-local-government': 'government-public-sector',
			'local-government': 'government-public-sector',
			'public-sector': 'government-public-sector',
			'government-public-sector': 'government-public-sector',
			'energy-utilities': 'energy-oil-gas',
			'oil-gas': 'energy-oil-gas',
			'oil-and-gas': 'energy-oil-gas',
			'energy-oil-gas': 'energy-oil-gas',
			'social-services': 'legal-social-services',
			'legal-social-services': 'legal-social-services'
		};

		return map[key] || key;
	}

	selectedCase.industry = normalizeIndustryKey(selectedCase.industry);

	function setActiveChip(scope, group, value) {
		var chips = scope === 'white' ? whiteFilterChips : caseFilterChips;
		chips
			.filter(function (chip) { return chip.getAttribute('data-filter-group') === group; })
			.forEach(function (chip) {
				chip.classList.toggle('active', chip.getAttribute('data-filter-value') === value);
				var parent = chip.closest('li');
				if (parent) {
					parent.classList.toggle('active', chip.classList.contains('active'));
				}
			});
	}

	function updateActiveCount() {
		var count = 0;
		if (selectedCase.industry) {
			count += 1;
		}
		if (selectedCase.topic) {
			count += 1;
		}

		if (caseFilterCount) {
			caseFilterCount.textContent = count + ' active ' + (count === 1 ? 'filter' : 'filters');
		}
	}

	function applyCaseFilters() {
		var visibleCaseCards = 0;
		caseCards.forEach(function (card) {
			var cardIndustry = normalizeIndustryKey(card.getAttribute('data-industry') || '');
			var cardTopics = (card.getAttribute('data-topics') || '').split(',').filter(Boolean);

			var matchesIndustry = !selectedCase.industry || selectedCase.industry === cardIndustry;
			var matchesTopic = !selectedCase.topic || cardTopics.indexOf(selectedCase.topic) !== -1;

			var isVisible = matchesIndustry && matchesTopic;
			card.style.display = isVisible ? '' : 'none';
			if (isVisible) {
				visibleCaseCards += 1;
			}
		});

		if (caseEmptyState) {
			caseEmptyState.style.display = visibleCaseCards === 0 ? 'block' : 'none';
		}

	}

	function applyWhiteFilters() {
		var visibleWhiteCards = 0;
		whitePaperCards.forEach(function (card) {
			var haystack = String(card.getAttribute('data-filter-text') || '').toLowerCase();
			var topicTerms = selectedWhite.topic ? (topicTermsByKey[selectedWhite.topic] || [selectedWhite.topic.replace(/-/g, ' ')]) : [];

			var matchesTopic = !selectedWhite.topic || topicTerms.some(function (term) {
				return haystack.indexOf(String(term).toLowerCase()) !== -1;
			});

			var isVisible = matchesTopic;
			card.style.display = isVisible ? '' : 'none';
			if (isVisible) {
				visibleWhiteCards += 1;
			}
		});

		if (whiteEmptyState) {
			whiteEmptyState.style.display = visibleWhiteCards === 0 ? 'block' : 'none';
		}

	}

	function updateUrl() {
		if (!window.history || !window.history.replaceState) {
			return;
		}

		var url = new URL(window.location.href);
		url.searchParams.delete('industry');
		url.searchParams.delete('topic');

		if (selectedCase.industry) {
			url.searchParams.set('case_industry', selectedCase.industry);
		} else {
			url.searchParams.delete('case_industry');
		}

		if (selectedCase.topic) {
			url.searchParams.set('case_topic', selectedCase.topic);
		} else {
			url.searchParams.delete('case_topic');
		}

		if (selectedWhite.topic) {
			url.searchParams.set('white_topic', selectedWhite.topic);
		} else {
			url.searchParams.delete('white_topic');
		}

		window.history.replaceState({}, '', url.toString());
	}

	caseFilterChips.forEach(function (chip) {
		chip.addEventListener('click', function (event) {
			event.preventDefault();
			var group = chip.getAttribute('data-filter-group');
			var value = chip.getAttribute('data-filter-value') || '';

			selectedCase[group] = value;
			setActiveChip('case', group, value);
			updateActiveCount();
			applyCaseFilters();
			applyWhiteFilters();
			updateUrl();
		});
	});

	whiteFilterChips.forEach(function (chip) {
		chip.addEventListener('click', function (event) {
			event.preventDefault();
			var group = chip.getAttribute('data-filter-group');
			var value = chip.getAttribute('data-filter-value') || '';

			selectedWhite[group] = value;
			setActiveChip('white', group, value);
			applyWhiteFilters();
			updateUrl();
		});
	});

	if (resetLink) {
		resetLink.addEventListener('click', function (event) {
			event.preventDefault();
			selectedCase.industry = '';
			selectedCase.topic = '';
			setActiveChip('case', 'industry', '');
			setActiveChip('case', 'topic', '');
			updateActiveCount();
			applyCaseFilters();
			applyWhiteFilters();
			updateUrl();
		});
	}

	if (whiteResetLink) {
		whiteResetLink.addEventListener('click', function (event) {
			event.preventDefault();
			selectedWhite.topic = '';
			setActiveChip('white', 'topic', '');
			applyWhiteFilters();
			updateUrl();
		});
	}

	setActiveChip('case', 'industry', selectedCase.industry || '');
	setActiveChip('case', 'topic', selectedCase.topic || '');
	setActiveChip('white', 'topic', selectedWhite.topic || '');
	updateActiveCount();
	applyCaseFilters();
	applyWhiteFilters();
})();
</script>

@endsection
