<?php

namespace App\Http\Controllers;

use App\Services\AzureMailService;
use App\Services\SecurityEventRecorder;
use App\Support\ReadingTime;
use App\Support\ServiceUrl;
use App\Support\CareerAvailability;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class HomeController extends Controller
{
    public function index()
    {
        $dbErrorMessage = null;

        [$offers, $industryListings, $blogs, $videos] = [
            $this->offers($dbErrorMessage),
            $this->industryListings($dbErrorMessage),
            $this->recentBlogs($dbErrorMessage),
            $this->recentVideos($dbErrorMessage),
        ];

        return view('home.index', [
            'offers' => $offers,
            'industryListings' => $industryListings,
            'blogs' => $blogs,
            'videos' => $videos,
            'recaptchaSiteKey' => config('services.recaptcha.site_key', ''),
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function contact()
    {
        return view('contact.index', [
            'recaptchaSiteKey' => config('services.recaptcha.site_key', ''),
        ]);
    }

    public function announcements()
    {
        $announcement = null;
        $dbErrorMessage = null;

        try {
            if (Schema::hasTable('announcements')) {
                $announcement = DB::table('announcements')
                    ->where('is_active', true)
                    ->orderByDesc('published_at')
                    ->orderByDesc('id')
                    ->first();
            }
        } catch (\Throwable $e) {
            Log::warning('Announcements query failed; showing friendly fallback', ['error' => $e->getMessage()]);
            $dbErrorMessage = 'We are temporarily unable to load announcements. Please try again in a few moments.';
        }

        return view('announcements.index', [
            'announcement' => $announcement,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function contactThankYou()
    {
        return view('contact.thank-you');
    }

    public function allPartners()
    {
        return view('company.partners');
    }

    public function events()
    {
        $events = collect();
        $dbErrorMessage = null;

        try {
            if (!Schema::hasTable('events')) {
                return view('events.index', [
                    'events' => $events,
                    'dbErrorMessage' => $dbErrorMessage,
                ]);
            }

            $eventColumns = ['id', 'start_date', 'title', 'body', 'url'];
            foreach (['start_time', 'timezone', 'recorded_url'] as $optionalColumn) {
                if (Schema::hasColumn('events', $optionalColumn)) {
                    $eventColumns[] = $optionalColumn;
                }
            }

            $events = DB::table('events')
                ->select($eventColumns)
                ->when(Schema::hasColumn('events', 'event_type'), function ($query) {
                    $query->where(function ($normalEvents) {
                        $normalEvents
                            ->whereRaw("LOWER(TRIM(COALESCE(event_type, ''))) = ?", ['normal'])
                            ->orWhereNull('event_type')
                            ->orWhereRaw("TRIM(event_type) = ''");
                    });
                })
                ->orderByDesc('id')
                ->get()
                ->map(function ($event) {
                    $eventDate = $this->parseEventDate(
                        (string) ($event->start_date ?? ''),
                        (string) ($event->start_time ?? ''),
                        (string) ($event->timezone ?? 'CST')
                    );

                    $eventTimestamp = $eventDate?->timestamp;
                    $currentTimestamp = now()->timestamp;
                    $eventUrl = (string) ($event->url ?? '');
                    $recordedUrl = (string) ($event->recorded_url ?? '');

                    // This event already has a dedicated registration Blade.
                    // Use its named route so the public card always opens the
                    // existing design and never depends on a stored localhost URL.
                    if (str_contains($eventUrl, '/events/sovereign-data-cloud-executive-briefing/register')) {
                        $eventUrl = route('events.sovereign-data-cloud.register');
                    }

                    $formattedDate = 'Date to be announced';
                    if ($eventDate) {
                        $day = (int) $eventDate->format('j');
                        $suffix = match (true) {
                            in_array($day % 100, [11, 12, 13], true) => 'th',
                            $day % 10 === 1 => 'st',
                            $day % 10 === 2 => 'nd',
                            $day % 10 === 3 => 'rd',
                            default => 'th',
                        };
                        $formattedDate = $day.$suffix.' '.$eventDate->format('M, Y')
                            .(!empty($event->start_time) ? ' '.$eventDate->format('g:i A').' '.($event->timezone ?? 'CST') : '');
                    }

                    $buttonText = 'View Recording';
                    $buttonHref = $recordedUrl ?: '#';
                    $buttonClass = 'btn-recording';
                    $buttonIcon = '<i class="icofont-play-alt-2"></i>';
                    $buttonStyle = '';
                    $buttonDisabled = false;

                    if (!$eventDate) {
                        $buttonText = $eventUrl !== '' ? 'Register' : 'Registration coming soon';
                        $buttonHref = $eventUrl ?: '#';
                        $buttonClass = $eventUrl !== '' ? 'btn-register' : 'btn-no-recording';
                        $buttonIcon = '<i class="icofont-ui-calendar"></i>';
                        $buttonStyle = '';
                        $buttonDisabled = $eventUrl === '';
                    } elseif ($eventTimestamp > $currentTimestamp) {
                        $buttonText = 'Register';
                        $buttonHref = $eventUrl ?: '#';
                        $buttonClass = 'btn-register';
                        $buttonIcon = '<i class="icofont-ui-calendar"></i>';
                        $buttonStyle = '';
                    } elseif ($recordedUrl === '') {
                        $buttonText = 'Recording not available';
                        $buttonHref = '#';
                        $buttonClass = 'btn-no-recording';
                        $buttonIcon = '<i class="icofont-info-circle"></i>';
                        $buttonStyle = '';
                        $buttonDisabled = true;
                    }

                    $eventBody = (string) ($event->body ?? '');
                    $fullDescription = $this->makePlainText($eventBody);
                    $fullDescriptionHtml = $this->sanitizeEventRichText($eventBody);
                    $hasRichFormatting = preg_match(
                        '/<(?:p|br|strong|b|em|i|u|s|h[2-6]|ul|ol|li|blockquote|code|pre|a)\b/i',
                        $fullDescriptionHtml
                    ) === 1;

                    return (object) [
                        'id' => $event->id,
                        'start_date' => $event->start_date,
                        'title' => $event->title,
                        'body' => $event->body,
                        'url' => $eventUrl,
                        'recorded_url' => $recordedUrl,
                        'event_timestamp' => $eventTimestamp,
                        'is_past' => $eventDate && $eventTimestamp <= $currentTimestamp,
                        'formatted_date' => $formattedDate,
                        // Decode editor-generated entities before Blade safely
                        // escapes the plain-text card copy. Without this,
                        // stored "&amp;" becomes visible as the literal text
                        // "&amp;" after Blade escapes it a second time.
                        'truncated_title' => $this->makePreviewText((string) ($event->title ?? ''), 60),
                        'truncated_body' => $this->makePreviewText((string) ($event->body ?? ''), 180),
                        'full_title' => $this->makePlainText((string) ($event->title ?? '')),
                        'full_description' => $fullDescription,
                        'full_description_html' => $fullDescriptionHtml,
                        'has_more_description' => Str::length($fullDescription) > 180 || $hasRichFormatting,
                        'button_text' => $buttonText,
                        'button_href' => $buttonHref,
                        'button_class' => $buttonClass,
                        'button_icon' => $buttonIcon,
                        'button_style' => $buttonStyle,
                        'button_disabled' => $buttonDisabled,
                    ];
                })
                ->filter()
                ->values();
        } catch (\Throwable $e) {
            Log::warning('Events query failed; showing friendly fallback', ['error' => $e->getMessage()]);
            $dbErrorMessage = 'We are temporarily unable to load events. Please try again in a few moments.';
        }

        return view('events.index', [
            'events' => $events,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    /**
     * Keep the formatting produced by the event editor while preventing stored
     * HTML from injecting scripts, inline handlers, styles, or unsafe URLs.
     */
    private function sanitizeEventRichText(string $html): string
    {
        $html = preg_replace(
            '#<(script|style|iframe|object|embed|form)[^>]*>.*?</\1\s*>#is',
            '',
            $html
        ) ?? '';

        $html = strip_tags(
            $html,
            '<p><br><strong><b><em><i><u><s><h2><h3><h4><h5><h6><ul><ol><li><blockquote><code><pre><a>'
        );

        // Formatting is retained, but editor-supplied attributes are removed.
        // This also removes javascript: URLs and on* event handlers.
        return preg_replace_callback(
            '/<([a-z][a-z0-9]*)\b[^>]*>/i',
            static fn (array $match): string => '<'.strtolower($match[1]).'>',
            $html
        ) ?? '';
    }

    private function parseEventDate(string $value, string $time = '', string $timezone = 'CST'): ?Carbon
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        foreach (['d/m/Y', 'Y-m-d', 'Y-m-d H:i:s', \DateTimeInterface::RFC3339, \DateTimeInterface::ATOM] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $value);
                if ($date !== false) {
                    if ($time !== '' && preg_match('/^\d{2}:\d{2}$/', $time)) {
                        [$hour, $minute] = array_map('intval', explode(':', $time));
                        $date->setTimezone(match ($timezone) {
                            'EST' => 'America/New_York',
                            'MST' => 'America/Denver',
                            'PST' => 'America/Los_Angeles',
                            'UTC' => 'UTC',
                            default => 'America/Chicago',
                        })->setTime($hour, $minute);
                    }
                    return $date;
                }
            } catch (\Throwable $e) {
                // Try the next supported format.
            }
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function company()
    {
        $dbErrorMessage = null;

        $portfolioItems = $this->safeDb(function () {
            if (!Schema::hasTable('company_portfolios')) {
                return collect();
            }

            return DB::table('company_portfolios')
                ->where('is_active', 1)
                ->orderBy('display_order')
                ->orderBy('id')
                ->get()
                ->map(function ($item) {
                    $features = [];
                    if (!empty($item->features)) {
                        $decoded = json_decode((string) $item->features, true);
                        if (is_array($decoded)) {
                            $features = array_values(array_filter(array_map('trim', $decoded)));
                        }
                    }

                    return (object) [
                        'title' => $item->title,
                        'category' => $item->category,
                        'short_description' => $item->short_description,
                        'long_description' => $item->long_description,
                        'features' => $features,
                        'logo_url' => !empty($item->logo_path) ? asset('storage/' . ltrim((string) $item->logo_path, '/')) : null,
                        'cta_label' => $item->cta_label,
                        'cta_url' => $item->cta_url,
                    ];
                })
                ->values();
        }, $dbErrorMessage);

        if ($portfolioItems->isEmpty()) {
            $portfolioItems = $this->defaultPortfolioItems();
        }

        $adBanners = $this->safeDb(function () {
            if (!Schema::hasTable('website_ad_banners')) {
                return collect();
            }

            return DB::table('website_ad_banners')
                ->where('is_active', 1)
                ->whereIn('page', ['company', 'global'])
                ->where(function ($query) {
                    $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
                })
                ->where(function ($query) {
                    $query->whereNull('ends_at')->orWhere('ends_at', '>=', now());
                })
                ->orderBy('display_order')
                ->orderByDesc('id')
                ->get()
                ->map(function ($banner) {
                    return (object) [
                        'headline' => $banner->headline,
                        'message' => $banner->message,
                        'button_label' => $banner->button_label,
                        'button_url' => $banner->button_url,
                        'background_style' => $banner->background_style,
                        'image_url' => !empty($banner->image_path) ? asset('storage/' . ltrim((string) $banner->image_path, '/')) : null,
                    ];
                })
                ->values();
        }, $dbErrorMessage);

        $coreValues = $this->safeDb(function () {
            $table = null;

            foreach (['core_values', 'core_value'] as $candidateTable) {
                if (Schema::hasTable($candidateTable)) {
                    $table = $candidateTable;
                    break;
                }
            }

            if (!$table) {
                return collect();
            }

            return DB::table($table)
                ->orderBy('id')
                ->get()
                ->map(function ($value) {
                    $title = $value->title ?? $value->name ?? $value->core_value_title ?? null;
                    $body = $value->body ?? $value->description ?? $value->content ?? null;
                    $icon = $value->icon_font ?? $value->icon ?? null;

                    return (object) [
                        'title' => $title,
                        'body' => $body,
                        'icon' => $icon,
                    ];
                })
                ->filter(fn ($value) => !empty($value->title) || !empty($value->body))
                ->values();
        }, $dbErrorMessage);

        if ($coreValues->isEmpty()) {
            $coreValues = $this->defaultCoreValues();
            $dbErrorMessage = null;
        }

        $caseStudyCount = $this->safeDb(function () {
            if (!Schema::hasTable('industry_listings')) {
                return 0;
            }

            return (int) DB::table('industry_listings')->count();
        }, $dbErrorMessage) ?: 0;

        return view('company.index', [
            'portfolioItems' => $portfolioItems,
            'adBanners' => $adBanners,
            'coreValues' => $coreValues,
            'caseStudyCount' => $caseStudyCount,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function melaAi()
    {
        $dbErrorMessage = null;
        $melaPortfolio = $this->safeDb(function () {
            if (!Schema::hasTable('company_portfolios')) {
                return null;
            }

            return DB::table('company_portfolios')
                ->where('is_active', 1)
                ->where(function ($query) {
                    $query->where('cta_url', '/mela-ai')
                        ->orWhere('title', 'like', '%Mela%');
                })
                ->orderBy('display_order')
                ->orderBy('id')
                ->first();
        }, $dbErrorMessage);

        $demoVideos = $this->recentVideos($dbErrorMessage);
        $melaPageTitle = trim((string) (is_object($melaPortfolio) ? ($melaPortfolio->title ?? '') : ''));
        if ($melaPageTitle === '') {
            $melaPageTitle = 'Mela AI';
        }

        $melaPageDescription = trim((string) (is_object($melaPortfolio) ? ($melaPortfolio->short_description ?? '') : ''));
        if ($melaPageDescription === '') {
            $melaPageDescription = 'Discover Mela AI from Armely and how AI-driven solutions can improve productivity, decision-making, and customer outcomes.';
        }

        return view('services.mela-ai', [
            'melaPortfolio' => $melaPortfolio,
            'melaPageTitle' => $melaPageTitle,
            'melaPageDescription' => $melaPageDescription,
            'demoVideos' => $demoVideos,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function melaMeetingAssistant()
    {
        $dbErrorMessage = null;

        return view('services.mela-ai', [
            'isMeetingAssistant' => true,
            'meetingVideo' => $this->featuredMelaVideo($dbErrorMessage),
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function invoiceLens()
    {
        return view('services.invoice-lens');
    }

    public function career()
    {
        $dbErrorMessage = null;
        $careerListings = $this->safeDb(function () {
            return DB::table('career')
                ->select('id', 'job_id', 'public_token', 'job_title as title', 'job_location as location', 'job_type', 'job_deadline')
                ->orderBy('id', 'desc')
                ->get();
        }, $dbErrorMessage);

        $careerListings = collect($careerListings)->map(function ($job) {
            $job->availability = CareerAvailability::status($job->job_deadline ?? null);

            return $job;
        });

        return view('company.career', [
            'careerListings' => $careerListings,
            'openCareerCount' => $careerListings->where('availability', 'Open')->count(),
            'unverifiedCareerCount' => $careerListings->where('availability', 'Unknown')->count(),
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function team()
    {
        $dbErrorMessage = null;
        $teamMembers = $this->safeDb(function () {
            return DB::table('team')
                ->select('id', 'team_name as name', 'team_title as position', 'team_body as bio', 'team_image as image', 'facebook', 'x', 'linkedin', 'instagram')
                ->get();
        }, $dbErrorMessage);

        // Group team members by hierarchy
        $hierarchy = [
            'Executive Leadership' => [],
            'Senior Management' => [],
            'Management' => [],
            'Technical Team' => [],
            'Other' => []
        ];

        foreach ($teamMembers as $member) {
            $title = strtolower($member->position);

            if (str_contains($title, 'ceo') || str_contains($title, 'president') || str_contains($title, 'founder')) {
                $hierarchy['Executive Leadership'][] = $member;
            } elseif (str_contains($title, 'director') || str_contains($title, 'dir.')) {
                $hierarchy['Senior Management'][] = $member;
            } elseif (str_contains($title, 'manager')) {
                $hierarchy['Management'][] = $member;
            } elseif (str_contains($title, 'engineer') || str_contains($title, 'developer')) {
                $hierarchy['Technical Team'][] = $member;
            } else {
                $hierarchy['Other'][] = $member;
            }
        }

        return view('company.team', [
            'hierarchy' => $hierarchy,
        ]);
    }

    public function customerStories()
    {
        $dbErrorMessage = null;
        $testimonials = $this->safeDb(function () {
            $query = DB::table('customer_stories')
                ->select('id', 'name', 'position', 'company', 'pdf_url', 'body_content', 'profile', 'created_at');

            if (Schema::hasColumn('customer_stories', 'reviewed_at')) {
                $query->addSelect('reviewed_at');
            }
            if (Schema::hasColumn('customer_stories', 'reviewed_by')) {
                $query->addSelect('reviewed_by');
            }

            return $query->orderBy('id', 'desc')->get();
        }, $dbErrorMessage);

        $caseStudyCount = $this->safeDb(function () {
            if (!Schema::hasTable('industry_listings')) {
                return 0;
            }

            return (int) DB::table('industry_listings')->count();
        }, $dbErrorMessage) ?: 0;

        return view('customer-stories.index', [
            'testimonials' => $testimonials,
            'caseStudyCount' => $caseStudyCount,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function customerStoryShow(int $story)
    {
        $dbErrorMessage = null;
        $testimonial = $this->safeDb(function () use ($story) {
            $query = DB::table('customer_stories')
                ->select('id', 'name', 'position', 'company', 'pdf_url', 'body_content', 'profile', 'created_at');

            if (Schema::hasColumn('customer_stories', 'reviewed_at')) {
                $query->addSelect('reviewed_at');
            }
            if (Schema::hasColumn('customer_stories', 'reviewed_by')) {
                $query->addSelect('reviewed_by');
            }

            return $query->where('id', $story)->first();
        }, $dbErrorMessage);

        abort_unless($testimonial, 404);

        $relatedStories = $this->safeDb(function () use ($story) {
            $query = DB::table('customer_stories')
                ->select('id', 'name', 'position', 'company', 'pdf_url', 'body_content', 'profile', 'created_at');

            if (Schema::hasColumn('customer_stories', 'reviewed_at')) {
                $query->addSelect('reviewed_at');
            }
            if (Schema::hasColumn('customer_stories', 'reviewed_by')) {
                $query->addSelect('reviewed_by');
            }

            return $query->where('id', '!=', $story)->orderBy('id', 'desc')->limit(3)->get();
        }, $dbErrorMessage);

        return view('customer-stories.show', [
            'testimonial' => $testimonial,
            'relatedStories' => $relatedStories,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function socialImpact()
    {
        $dbErrorMessage = null;

        $gallery = $this->safeDb(function () {
            return DB::table('social_impact')
                ->select('id', 'secure_id', 'title', 'body', 'snippet', 'image_url', 'posted_date', 'category')
                ->orderBy('id', 'desc')
                ->get();
        }, $dbErrorMessage);

        $socialImpact = $this->safeDb(function () {
            return DB::table('social_impact')
                ->select('id', 'secure_id', 'title', 'body', 'snippet', 'image_url', 'posted_date', 'category')
                ->where('category', 'new')
                ->orderBy('id', 'desc')
                ->limit(4)
                ->get();
        }, $dbErrorMessage);

        return view('company.social-impact', [
            'gallery' => $gallery,
            'socialImpact' => $socialImpact,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function services()
    {
        $dbErrorMessage = null;
        $services = $this->safeDb(function () {
            return DB::table('services_lists')
                ->select('id', 'title', 'image', 'body')
                ->paginate(6);
        }, $dbErrorMessage);

        return view('services.index', [
            'services' => $services,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function serviceDetails($name)
    {
        $requestedName = strtolower(trim((string) $name));
        $name = $this->normalizeServiceDetailSlug($name);
        $canonicalName = ServiceUrl::canonicalSlug($name);

        if ($canonicalName !== '' && $requestedName !== '' && $canonicalName !== $requestedName) {
            return redirect()->route('services.show', ['name' => $canonicalName], 301);
        }

        // Freemiums is a valid service-details page backed by a dedicated partial.
        if (strtolower($name) === 'freemiums') {
            $dbErrorMessage = null;

            $freemiums = $this->safeDb(function () {
                return DB::table('freemium')
                    ->select('title', 'body', 'image_url', 'url_get_name', 'snippet')
                    ->orderByDesc('id')
                    ->get();
            }, $dbErrorMessage);

            return view('services.details', [
                'service' => (object) ['title' => 'Freemiums'],
                'relatedServices' => collect(),
                'freemiums' => $freemiums ?? collect(),
                'serviceName' => $name,
                'dbErrorMessage' => $dbErrorMessage,
                'recaptchaSiteKey' => config('services.recaptcha.site_key', ''),
            ]);
        }

        $dbErrorMessage = null;

        $service = $this->safeDb(function () use ($name) {
            return DB::table('services_lists')
                ->select('id', 'title', 'body', 'image', 'updated_at', 'created_at')
                ->orderByDesc('id')
                ->get()
                ->first(function ($row) use ($name) {
                    $title = trim((string) ($row->title ?? ''));

                    return ServiceUrl::canonicalSlug($title) === $name
                        || strtolower($title) === strtolower($name)
                        || ServiceUrl::canonicalSlug((string) ($row->url_name ?? '')) === $name;
                });
        }, $dbErrorMessage);

        if (!is_object($service) || $service instanceof \Illuminate\Support\Collection || !isset($service->id)) {
            $service = null;
        }

        if (!$service) {
            $service = (object) [
                'id' => 0,
                'title' => Str::headline(str_replace('-', ' ', $name)),
                'body' => 'This service overview is temporarily unavailable, but our team can still help. Use the form below and we will follow up with the right specialist.',
                'image' => null,
            ];
        }

        if (strtolower((string) $name) === 'fractional-dba') {
            $service->title = 'Fractional DBA';
        }

        $relatedServices = $this->safeDb(function () use ($service) {
            if (empty($service->id)) {
                return collect();
            }

            return DB::table('services_lists')
                ->where('id', '!=', $service->id)
                ->orderBy('id', 'desc')
                ->limit(3)
                ->get();
        }, $dbErrorMessage);

        return view('services.details', [
            'service' => $service,
            'relatedServices' => $relatedServices,
            'serviceName' => $name,
            'dbErrorMessage' => $dbErrorMessage,
            'recaptchaSiteKey' => config('services.recaptcha.site_key', ''),
        ]);
    }

    private function normalizeServiceDetailSlug(string $name): string
    {
        return ServiceUrl::canonicalSlug($name) ?: $name;
    }

    private function normalizeIndustrySlug(string $name): string
    {
        $slug = Str::slug(Str::lower(trim($name)));

        return [
            'agriculture' => 'agriculture-cannabis',
            'cannabis' => 'agriculture-cannabis',
            'education' => 'higher-education',
            'financial_services' => 'financial-services',
            'local-government' => 'state-local-government',
            'nonprofit' => 'nonprofit-social-services',
            'legal' => 'professional-services',
            'oil-and-gas' => 'energy',
            'oil-gas' => 'energy',
            'professional-services' => 'professional-services',
            'professionals-services' => 'professional-services',
            'social-services' => 'nonprofit-social-services',
            'state-government' => 'state-local-government',
            'transportation' => 'transportation-logistics',
            'utilities' => 'energy',
        ][$slug] ?? $slug;
    }

    private function industryPages(): array
    {
        return [
            'healthcare' => [
                'label' => 'Healthcare',
                'route_label' => 'healthcare',
                'view' => 'industries.healthcare_blade',
                'description' => 'Compliance-first data, AI, and Microsoft 365 modernization for healthcare organizations.',
            ],
            'energy' => [
                'label' => 'Energy / Oil & Gas',
                'route_label' => 'energy',
                'view' => 'industries.energy_blade',
                'description' => 'Operational visibility, invoice automation, and field workflow efficiency for energy teams.',
            ],
            'financial-services' => [
                'label' => 'Financial Services',
                'route_label' => 'financial-services',
                'view' => 'industries.financial_services_blade',
                'description' => 'Regulatory-ready Microsoft, data, and AI solutions for banks, insurers, and advisors.',
            ],
            'higher-education' => [
                'label' => 'Higher Education',
                'route_label' => 'higher-education',
                'view' => 'industries.higher_education_blade',
                'description' => 'Governed AI, institutional analytics, and Microsoft 365 controls for colleges and universities.',
            ],
            'manufacturing' => [
                'label' => 'Manufacturing',
                'route_label' => 'manufacturing',
                'view' => 'industries.manufacturing_blade',
                'description' => 'Production reporting, operational data, and automation for modern manufacturing teams.',
            ],
            'nonprofit-social-services' => [
                'label' => 'Nonprofit & Social Services',
                'route_label' => 'nonprofit-social-services',
                'view' => 'industries.nonprofit_social_services_blade',
                'description' => 'Mission-focused analytics, workflow automation, and Microsoft platform support for service organizations.',
            ],
            'professional-services' => [
                'label' => 'Professional Services',
                'route_label' => 'professional-services',
                'view' => 'industries.professional_services_blade',
                'description' => 'Client delivery, project, and knowledge-work automation for consulting and service firms.',
            ],
            'state-local-government' => [
                'label' => 'State & Local Government',
                'route_label' => 'state-local-government',
                'view' => 'industries.state_local_government_blade',
                'description' => 'Public-sector governance, reporting, and secure digital services for government teams.',
            ],
            'transportation-logistics' => [
                'label' => 'Transportation & Logistics',
                'route_label' => 'transportation-logistics',
                'view' => 'industries.transportation_logistics_blade',
                'description' => 'Shipment visibility, dispatch workflows, and analytics for logistics and transportation operations.',
            ],
            'agriculture-cannabis' => [
                'label' => 'Agriculture & Cannabis',
                'route_label' => 'agriculture-cannabis',
                'view' => 'industries.agriculture_cannabis',
                'description' => 'Data, automation, and reporting for agricultural and cannabis operations.',
            ],
        ];
    }

    public function submitConsultation(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc,dns,filter', 'max:255'],
            'organization' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^\+?[0-9][0-9\s().-]{6,19}$/'],
            'service_type' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
            'website' => ['nullable', 'string', 'max:255'], // honeypot
            'g-recaptcha-response' => ['required', 'string'],
        ], [
            'name.required' => 'Name is required.',
            'email.required' => 'Email is required.',
            'email.email' => 'Invalid email format.',
            'phone.regex' => 'Please enter a valid phone number.',
            'service_type.required' => 'Service of interest is required.',
            'message.required' => 'Message is required.',
            'g-recaptcha-response.required' => 'Please verify you are not a robot.',
        ]);

        // Honeypot trap
        if (!empty($data['website'])) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Spam detected.'], 400)
                : back()->withErrors(['form' => 'Spam detected.'])->withInput();
        }

        if (!$this->verifyRecaptcha($data['g-recaptcha-response'])) {
            app(SecurityEventRecorder::class)->recordCaptchaFailure($request, $data['email'], 'consultation');
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'reCAPTCHA verification failed. Please try again.'], 400)
                : back()->withErrors(['captcha' => 'reCAPTCHA verification failed. Please try again.'])->withInput();
        }

        $blockedDomains = ['registry.godaddy', 'kr.slembassy.gov.sl'];
        $email = strtolower($data['email']);
        foreach ($blockedDomains as $blocked) {
            if (Str::endsWith($email, '@' . $blocked)) {
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => 'Email domain is not allowed.'], 400)
                    : back()->withErrors(['email' => 'Email domain is not allowed.'])->withInput();
            }
        }

        if (!AzureMailService::isDeliverableEmail($email)) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Please provide a valid email that can receive messages.'], 422)
                : back()->withErrors(['email' => 'Please provide a valid email that can receive messages.'])->withInput();
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');

        $payload = [
            'name' => $data['name'],
            'email' => $email,
            'organization' => $data['organization'] ?? '',
            'phone' => $data['phone'] ?? '',
            'message' => $data['message'],
        ];

        if (Schema::hasColumn('consultation', 'service_type')) {
            $payload['service_type'] = $data['service_type'];
        } elseif (Schema::hasColumn('consultation', 'service_name')) {
            $payload['service_name'] = $data['service_type'];
        }

        if (Schema::hasColumn('consultation', 'created_at')) {
            $payload['created_at'] = $now;
        } elseif (Schema::hasColumn('consultation', 'date_now')) {
            $payload['date_now'] = Carbon::now()->format('Y-m-d');
        }

        // Handle legacy tables where id is not AUTO_INCREMENT
        if (Schema::hasColumn('consultation', 'id')) {
            $maxId = DB::table('consultation')->max('id');
            $payload['id'] = is_numeric($maxId) ? ((int) $maxId + 1) : 1;
        }

        DB::table('consultation')->insert($payload);

        $this->notifyConsultationViaGraph(
            $data['name'],
            $email,
            $data['organization'] ?? '',
            $data['phone'] ?? '',
            $data['service_type'],
            $data['message']
        );

        $successMessage = 'Your consultation request has been submitted successfully!';

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => $successMessage])
            : back()->with('success', $successMessage);
    }

    public function jobBoard(Request $request, $publicToken = null)
    {
        $publicToken = $publicToken ?? $request->query('token');
        $dbErrorMessage = null;

        if (!$publicToken) {
            return redirect()->route('career.index');
        }

        $job = $this->safeDb(function () use ($publicToken) {
            return DB::table('career')
                ->where('public_token', $publicToken)
                ->first();
        }, $dbErrorMessage);

        if (!$job) {
            abort(404);
        }

        // Check if the job deadline has passed. Keep the posting open through the end of its deadline date.
        if ($job->job_deadline && Carbon::parse($job->job_deadline)->endOfDay()->lt(Carbon::now())) {
            return redirect()->route('career.index')->with('error', 'This job posting has expired and is no longer accepting applications.');
        }

        return view('company.job-board', [
            'job' => $job,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function socialImpactDetails($secure_id)
    {
        $dbErrorMessage = null;

        $initiative = $this->safeDb(function () use ($secure_id) {
            return DB::table('social_impact')
                ->where('secure_id', $secure_id)
                ->first();
        }, $dbErrorMessage);

        if (!$initiative) {
            $initiative = (object) [
                'secure_id' => $secure_id,
                'title' => 'Social Impact Story',
                'category' => 'community',
                'posted_date' => now()->toDateString(),
                'image_url' => '',
                'body' => 'This story is temporarily unavailable while our live content connection is offline. Please check back shortly or return to the Social Impact page.',
            ];
        }

        // Fetch related stories (excluding the current one, limit to 3)
        $relatedStories = $this->safeDb(function () use ($secure_id) {
            return DB::table('social_impact')
                ->where('secure_id', '!=', $secure_id)
                ->orderBy('id', 'desc')
                ->limit(3)
                ->get();
        }, $dbErrorMessage);

        return view('company.social-impact-show', [
            'initiative' => $initiative,
            'relatedStories' => $relatedStories,
            'dbErrorMessage' => $dbErrorMessage,
        ]);
    }

    public function applications(Request $request)
    {
        $jobId = $request->query('job-details') ?? $request->query('id');
        $jobTitle = $request->query('title');

        if (!$jobId) {
            return redirect()->route('career.index');
        }

        // If title is missing, try to resolve from DB
        if (!$jobTitle) {
            $dbErrorMessage = null;
            $job = $this->safeDb(function () use ($jobId) {
                return DB::table('career')->where(function ($query) use ($jobId) {
                    $query->where('job_id', $jobId)
                        ->orWhere('id', $jobId);
                })->first();
            }, $dbErrorMessage);

            if (!$job) {
                $jobTitle = 'Selected Position';
            } else {
                $jobTitle = $job->job_title ?? $jobTitle;
            }
            
            // Check if the job deadline has passed. Keep the posting open through the end of its deadline date.
            if ($job && $job->job_deadline && Carbon::parse($job->job_deadline)->endOfDay()->lt(Carbon::now())) {
                return redirect()->route('career.index')->with('error', 'This job posting has expired and is no longer accepting applications.');
            }
        } else {
            // If title provided but need to validate deadline
            $dbErrorMessage = null;
            $job = $this->safeDb(function () use ($jobId) {
                return DB::table('career')->where(function ($query) use ($jobId) {
                    $query->where('job_id', $jobId)
                        ->orWhere('id', $jobId);
                })->first();
            }, $dbErrorMessage);

            if ($job && $job->job_deadline && Carbon::parse($job->job_deadline)->endOfDay()->lt(Carbon::now())) {
                return redirect()->route('career.index')->with('error', 'This job posting has expired and is no longer accepting applications.');
            }
        }

        if (!$job || empty($job->public_token)) {
            return redirect()->route('career.index');
        }

        return redirect()->to(route('job-board.show', ['publicToken' => $job->public_token]) . '#apply');
    }

    public function submitApplication(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc,dns,filter', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^\+?[0-9][0-9\s().-]{6,19}$/'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'zip' => ['required', 'string', 'max:20'],
            'state' => ['required', 'string', 'max:100'],
            'cv' => ['required', 'file', 'mimes:pdf', 'max:5120'],
            'type' => ['required', 'string'],
            'position' => ['required', 'string'],
            'job_id' => ['required', 'string'],
            'website' => ['nullable', 'string', 'max:255'], // honeypot
            'g-recaptcha-response' => ['required', 'string'],
        ], [
            'cv.required' => 'Please upload your CV.',
            'cv.mimes' => 'The cv field must be a file of type: pdf.',
            'phone.regex' => 'Please enter a valid phone number.',
            'cv.max' => 'The CV file may not be larger than 5MB.',
            'type.required' => 'Please select a job type.',
            'position.required' => 'Job position is required.',
            'g-recaptcha-response.required' => 'Please verify that you are not a robot.',
        ]);

        // Honeypot trap
        if (!empty($data['website'])) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Spam detected.'], 400);
            }
            return back()->withErrors(['form' => 'Spam detected.'])->withInput();
        }

        if (!$this->verifyRecaptcha($data['g-recaptcha-response'])) {
            app(SecurityEventRecorder::class)->recordCaptchaFailure($request, $data['email'], 'career-application');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'reCAPTCHA verification failed. Please try again.'], 400);
            }
            return back()->withErrors(['captcha' => 'reCAPTCHA verification failed. Please try again.'])->withInput();
        }

        $normalizedEmail = AzureMailService::normalizeEmail((string) ($data['email'] ?? ''));
        if (!AzureMailService::isDeliverableEmail($normalizedEmail)) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Please provide a valid email that can receive messages.'], 422);
            }
            return back()->withErrors(['email' => 'Please provide a valid email that can receive messages.'])->withInput();
        }

        $cvPath = null;
        $cvUrl = null;
        if ($request->hasFile('cv')) {
            $cvFile = $request->file('cv');
            
            // Validate file exists and is readable
            if (!$cvFile->isValid()) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'CV file is invalid. Please try uploading again.'], 422);
                }
                return back()->withErrors(['cv' => 'CV file is invalid. Please try uploading again.'])->withInput();
            }
            
            // Additional validation for PDF
            if ($cvFile->getMimeType() !== 'application/pdf') {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'The cv field must be a file of type: pdf.'], 422);
                }
                return back()->withErrors(['cv' => 'The cv field must be a file of type: pdf.'])->withInput();
            }
            
            // Validate file size (max 10MB)
            if ($cvFile->getSize() > 10 * 1024 * 1024) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'CV file must not exceed 10MB.'], 422);
                }
                return back()->withErrors(['cv' => 'CV file must not exceed 10MB.'])->withInput();
            }
            
            // Store the file with error handling
            try {
                $cvPath = $cvFile->store('cv_uploads', 'local');
                
                // Verify file was actually stored
                if (!$cvPath) {
                    throw new \Exception('File storage returned empty path');
                }
                
                // Verify file exists at the expected location
                if (!Storage::disk('local')->exists($cvPath)) {
                    Log::error('CV file not found after upload', [
                        'cv_path' => $cvPath,
                    ]);
                    throw new \Exception('File was not stored correctly in the file system');
                }
                
                Log::info('CV file uploaded successfully', [
                    'cv_path' => $cvPath,
                    'file_size' => $cvFile->getSize(),
                ]);
            } catch (\Exception $e) {
                Log::error('CV file upload failed', [
                    'error' => $e->getMessage(),
                    'file_name' => $cvFile->getClientOriginalName(),
                    'file_size' => $cvFile->getSize(),
                ]);
                
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Failed to upload CV file. Please try again.'], 500);
                }
                return back()->withErrors(['cv' => 'Failed to upload CV file. Please try again.'])->withInput();
            }
        }

        $applicationDate = Carbon::now();
        $roleValue = strtolower($data['type']);

        // Store values needed for email notification before building DB payload
        $emailData = [
            'name' => $data['name'],
            'email' => $normalizedEmail,
            'phone' => $data['phone'] ?? '',
            'city' => $data['city'],
            'address' => $data['address'],
            'state' => $data['state'],
            'zip' => $data['zip'],
            'type' => $data['type'],
            'position' => $data['position'],
            'job_id' => $data['job_id'],
        ];

        // Build payload with flexible column mapping
        $payload = [
            'name' => $data['name'],
            'email' => $normalizedEmail,
            'city' => $data['city'],
            'phone' => $data['phone'] ?? '',
            'address' => $data['address'],
            'state' => $data['state'],
            'zip' => $data['zip'],
            'position' => $data['position'],
        ];

        if ($cvPath) {
            if (Schema::hasColumn('job_applications', 'cv')) {
                $payload['cv'] = basename($cvPath);
            } elseif (Schema::hasColumn('job_applications', 'cv_path')) {
                $payload['cv_path'] = $cvPath;
            } elseif (Schema::hasColumn('job_applications', 'resume')) {
                $payload['resume'] = basename($cvPath);
            }
        }

        if (Schema::hasColumn('job_applications', 'role')) {
            $payload['role'] = $roleValue;
        } elseif (Schema::hasColumn('job_applications', 'type')) {
            $payload['type'] = $data['type'];
        }

        if (Schema::hasColumn('job_applications', 'job_id')) {
            $payload['job_id'] = $data['job_id'];
        }

        if (Schema::hasColumn('job_applications', 'application_date')) {
            $payload['application_date'] = $applicationDate->format('Y-m-d H:i:s');
        } elseif (Schema::hasColumn('job_applications', 'created_at')) {
            $payload['created_at'] = $applicationDate;
        }

        // Handle legacy tables where id is not AUTO_INCREMENT
        if (Schema::hasColumn('job_applications', 'id')) {
            $maxId = DB::table('job_applications')->max('id');
            $payload['id'] = is_numeric($maxId) ? ((int) $maxId + 1) : 1;
        }

        $applicationId = null;
        try {
            if (Schema::hasTable('job_applications')) {
                if (isset($payload['id'])) {
                    DB::table('job_applications')->insert($payload);
                    $applicationId = $payload['id'];
                } else {
                    $applicationId = DB::table('job_applications')->insertGetId($payload);
                }
            } else {
                throw new \RuntimeException('The job applications table is unavailable.');
            }
        } catch (\Throwable $e) {
            Log::error('Job application insert failed', ['error' => $e->getMessage()]);
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to submit application. Please try again.'], 500);
            }
            return back()->withErrors(['form' => 'Failed to submit application. Please try again.'])->withInput();
        }

        $cvUrl = $cvPath && $applicationId ? route('admin.career.cv', ['id' => $applicationId]) : null;
        $this->notifyJobApplicationViaGraph($emailData, $cvUrl);
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => 'Application submitted successfully!']);
        }

        $publicToken = DB::table('career')
            ->where('job_id', $data['job_id'])
            ->value('public_token');

        return $publicToken
            ? redirect()->to(route('job-board.show', ['publicToken' => $publicToken]) . '#apply')->with('success', 'Application submitted successfully!')
            : redirect()->route('career.index')->with('success', 'Application submitted successfully!');
    }

    public function submitContact(Request $request)
    {
        try {
            // Normalize common user input quirks before validation.
            $normalizedEmail = preg_replace('/\s+/', '', trim((string) $request->input('email', '')));
            if (Str::startsWith(strtolower($normalizedEmail), 'mailto:')) {
                $normalizedEmail = substr($normalizedEmail, 7);
            }
            $request->merge(['email' => $normalizedEmail]);

            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email:filter', 'max:255'],
                'organization' => ['nullable', 'string', 'max:255'],
                'phone' => ['nullable', 'string', 'max:50', 'regex:/^\+?[0-9][0-9\s().-]{6,19}$/'],
                'message' => ['required', 'string'],
                'subject' => ['nullable', 'string', 'max:255'],
                'website' => ['nullable', 'string', 'max:255'], // honeypot
                'g-recaptcha-response' => ['required', 'string'],
            ], [
                'name.required' => 'Name is required.',
                'email.required' => 'Email is required.',
                'email.email' => 'Invalid email format.',
                'phone.regex' => 'Please enter a valid phone number.',
                'message.required' => 'Message is required.',
                'g-recaptcha-response.required' => 'Please verify you are not a robot.',
            ]);

            // Honeypot trap
            if (!empty($data['website'])) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Spam detected.'], 400);
                }
                return back()->withErrors(['form' => 'Spam detected.'])->withInput();
            }

            if (!$this->verifyRecaptcha($data['g-recaptcha-response'])) {
                app(SecurityEventRecorder::class)->recordCaptchaFailure($request, $data['email'], 'contact');
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'reCAPTCHA verification failed. Please try again.'], 400);
                }
                return back()->withErrors(['captcha' => 'reCAPTCHA verification failed. Please try again.'])->withInput();
            }

            $blockedDomains = ['registry.godaddy', 'kr.slembassy.gov.sl'];
            $email = strtolower($data['email']);
            foreach ($blockedDomains as $blocked) {
                if (Str::endsWith($email, '@' . $blocked)) {
                    if ($request->expectsJson()) {
                        return response()->json(['success' => false, 'message' => 'Email domain is not allowed.'], 400);
                    }
                    return back()->withErrors(['email' => 'Email domain is not allowed.'])->withInput();
                }
            }

            if (!AzureMailService::isDeliverableEmail($email)) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Please provide a valid email that can receive messages.'], 422);
                }
                return back()->withErrors(['email' => 'Please provide a valid email that can receive messages.'])->withInput();
            }

            $now = now()->format('Y-m-d H:i:s');

            DB::table('contacts')->insert([
                'name' => $data['name'],
                'email' => $email,
                'organization' => $data['organization'] ?? '',
                'phone' => $data['phone'] ?? '',
                'message' => $data['message'],
                'subject' => $data['subject'] ?? '',
                'sent_date' => $now,
            ]);

            try {
                $this->notifyViaGraph($data['name'], $email, $data['message'], $data['organization'] ?? '', $data['phone'] ?? '', $data['subject'] ?? '');
            } catch (\Exception $e) {
                Log::warning('Failed to send notification email', ['error' => $e->getMessage()]);
                // Continue anyway, the contact was saved
            }

            $successMessage = 'Your message has been sent successfully. We will contact you soon.';
            
            // Generate unique token for thank you page access
            $thankYouToken = bin2hex(random_bytes(16));
            session(['contact_thank_you_token' => $thankYouToken, 'contact_thank_you_time' => time()]);
            
            // Force save the session immediately
            session()->save();
            
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true, 
                    'message' => $successMessage,
                    'redirect_url' => '/contact/thank-you?token=' . $thankYouToken
                ]);
            }
            return back()->with('status', $successMessage);
        } catch (\Throwable $e) {
            Log::error('Contact form submission failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'An error occurred. Please try again later.'], 500);
            }
            return back()->withErrors(['form' => 'An error occurred. Please try again later.'])->withInput();
        }
    }

    public function industries()
    {
        return view('industries.index', [
            'industryPages' => $this->industryPages(),
        ]);
    }

    public function industryShow(string $industry)
    {
        $industryPages = $this->industryPages();
        $slug = $this->normalizeIndustrySlug($industry);

        abort_unless(isset($industryPages[$slug]), 404);

        return view('industries.show', [
            'industrySlug' => $slug,
            'industryPages' => $industryPages,
            'industryPage' => $industryPages[$slug],
            'industryView' => $industryPages[$slug]['view'],
        ]);
    }

    public function privacyPolicy()
    {
        return view('legal.privacy-policy');
    }

    public function support()
    {
        return view('contact.support');
    }

    private function offers(?string &$dbErrorMessage = null)
    {
        return $this->safeDb(function () {
            return DB::table('offers')
                ->select('id', 'title', 'body', 'image')
                ->orderBy('id')
                ->limit(3)
                ->get()
                ->map(function ($offer) {
                    $offer->image_path = $offer->image ? asset('images/offers/' . $offer->image) : asset('images/default-offer.png');
                    return $offer;
                });
        }, $dbErrorMessage);
    }

    private function industryListings(?string &$dbErrorMessage = null)
    {
        return $this->safeDb(function () {
            $query = DB::table('industry_listings')
                ->select('id', 'category', 'listing_image', 'body', 'pdf_url')
                ->orderByDesc('id');

            foreach (['title', 'outcome_tag', 'technology'] as $optionalColumn) {
                if (Schema::hasColumn('industry_listings', $optionalColumn)) {
                    $query->addSelect($optionalColumn);
                }
            }

            return $query
                ->get()
                ->map(function ($listing) {
                    $title = trim((string) ($listing->title ?? ''));
                    $category = trim((string) ($listing->category ?? 'Case Study'));
                    $displayTitle = $title !== ''
                        ? $title
                        : (Str::endsWith(Str::lower($category), 'case study') ? $category : $category . ' Case Study');

                    $listing->image_path = $listing->listing_image ? asset('images/case-study/' . $listing->listing_image) : asset('images/default-image.png');
                    $listing->pdf_link = $listing->pdf_url ? url('case_docs/' . $listing->pdf_url) : '#';
                    $listing->excerpt = $this->makePreviewText((string) ($listing->body ?? ''), 150);
                    $listing->slug = Str::slug($displayTitle) ?: 'case-study-' . (string) ($listing->id ?? 'resource');
                    return $listing;
                });
        }, $dbErrorMessage);
    }

    private function recentBlogs(?string &$dbErrorMessage = null)
    {
        return $this->safeDb(function () {
            $blogTable = $this->resolveBlogTable();
            if (!$blogTable) {
                return collect();
            }

            $blogIdColumn = $this->firstExistingColumn($blogTable, ['blog_id', 'id']);
            $titleColumn = $this->firstExistingColumn($blogTable, ['title', 'blog_title']);
            $authorColumn = $this->firstExistingColumn($blogTable, ['author', 'blog_author']);
            $dateColumn = $this->firstExistingColumn($blogTable, ['date', 'blog_date', 'created_at']);
            $bodyColumn = $this->firstExistingColumn($blogTable, ['body', 'description', 'content']);
            $imageColumn = $this->firstExistingColumn($blogTable, ['image_path', 'image', 'image_url']);
            $orderColumn = $this->firstExistingColumn($blogTable, ['id', 'blog_id', 'created_at']) ?? $blogIdColumn;
            $authorImageMap = $this->resolveAuthorImageMap();

            return DB::table($blogTable)
                ->selectRaw(($blogIdColumn ? $blogTable . '.' . $blogIdColumn : 'NULL') . ' as blog_id')
                ->selectRaw(($titleColumn ? $blogTable . '.' . $titleColumn : 'NULL') . ' as title')
                ->selectRaw(($authorColumn ? $blogTable . '.' . $authorColumn : 'NULL') . ' as author')
                ->selectRaw(($dateColumn ? $blogTable . '.' . $dateColumn : 'NULL') . ' as date')
                ->selectRaw(($bodyColumn ? $blogTable . '.' . $bodyColumn : 'NULL') . ' as body')
                ->selectRaw(($imageColumn ? $blogTable . '.' . $imageColumn : 'NULL') . ' as image_path')
                ->orderByDesc($blogTable . '.' . $orderColumn)
                ->limit(3)
                ->get()
                ->map(function ($blog) use ($authorImageMap) {
                    $blog->author_image = $this->resolveAuthorImageForName((string) ($blog->author ?? ''), $authorImageMap);
                    $blog->reading_time = ReadingTime::estimate($blog->body ?? '');
                    $blog->preview = $this->makePreviewText((string) ($blog->body ?? ''), 150);
                    return $blog;
                });
        }, $dbErrorMessage);
    }

    private function resolveBlogTable(): ?string
    {
        foreach (['blogs', 'blog'] as $table) {
            if (Schema::hasTable($table)) {
                return $table;
            }
        }

        return null;
    }

    private function firstExistingColumn(string $table, array $columns): ?string
    {
        foreach ($columns as $column) {
            if (Schema::hasColumn($table, $column)) {
                return $column;
            }
        }

        return null;
    }

    private function resolveAuthorImageMap(): array
    {
        if (!Schema::hasTable('team') || !Schema::hasColumn('team', 'team_name') || !Schema::hasColumn('team', 'team_image')) {
            return [];
        }

        return DB::table('team')
            ->whereNotNull('team_name')
            ->get(['team_name', 'team_image'])
            ->reduce(function (array $map, object $member) {
                $name = trim((string) ($member->team_name ?? ''));
                $image = trim((string) ($member->team_image ?? ''));

                if ($name === '' || $image === '') {
                    return $map;
                }

                $filename = basename($image);
                if (!is_file(public_path('images/team/' . $filename))) {
                    return $map;
                }

                $map[$name] = $filename;
                $map[Str::lower($name)] = $filename;

                return $map;
            }, []);
    }

    private function resolveAuthorImageForName(string $authorName, array $authorImageMap): ?string
    {
        $authorName = trim($authorName);
        if ($authorName === '') {
            return null;
        }

        return $authorImageMap[$authorName] ?? $authorImageMap[Str::lower($authorName)] ?? null;
    }

    private function makePreviewText(string $html, int $limit = 150): string
    {
        return Str::limit($this->makePlainText($html), $limit, '...');
    }

    private function makePlainText(string $html): string
    {
        // Remove script/style blocks completely so their content never leaks into snippets.
        $withoutBlocks = preg_replace('/<\s*(script|style)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', ' ', $html) ?? $html;
        $withBlockSpacing = preg_replace(
            '/<\s*\/?\s*(?:p|div|br|li|ul|ol|h[1-6]|blockquote|section|article)\b[^>]*>/i',
            ' ',
            $withoutBlocks
        ) ?? $withoutBlocks;

        $plainText = strip_tags($withBlockSpacing);
        for ($pass = 0; $pass < 3; $pass++) {
            $decoded = html_entity_decode($plainText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $plainText) {
                break;
            }
            $plainText = $decoded;
        }
        $normalized = preg_replace('/\s+/u', ' ', $plainText) ?? $plainText;

        return trim($normalized);
    }

    private function recentVideos(?string &$dbErrorMessage = null)
    {
        return $this->safeDb(function () {
            $videoTable = Schema::hasTable('videos') ? 'videos' : (Schema::hasTable('video') ? 'video' : null);

            if (!$videoTable) {
                return collect();
            }

            $selectColumns = ['url'];

            if (Schema::hasColumn($videoTable, 'video_title')) {
                $selectColumns[] = 'video_title';
            }

            if (Schema::hasColumn($videoTable, 'title')) {
                $selectColumns[] = 'title';
            }

            if (Schema::hasColumn($videoTable, 'video_name')) {
                $selectColumns[] = 'video_name';
            }

            return DB::table($videoTable)
                ->select($selectColumns)
                ->orderByDesc('id')
                ->limit(3)
                ->get()
                ->map(function ($video) {
                    $video->video_id = $this->extractYouTubeId($video->url ?? '');
                    $video->video_title = trim((string) ($video->video_title ?? $video->title ?? $video->video_name ?? ''));
                    return $video;
                })
                ->filter(fn ($video) => !empty($video->video_id))
                ->values();
        }, $dbErrorMessage);
    }

    private function featuredMelaVideo(?string &$dbErrorMessage = null): ?object
    {
        $video = $this->safeDb(function () {
            $videoTable = Schema::hasTable('videos') ? 'videos' : (Schema::hasTable('video') ? 'video' : null);

            if (!$videoTable || !Schema::hasColumn($videoTable, 'url')) {
                return null;
            }

            $selectColumns = ['url'];
            foreach (['title', 'video_title', 'video_name', 'description'] as $column) {
                if (Schema::hasColumn($videoTable, $column)) {
                    $selectColumns[] = $column;
                }
            }

            return DB::table($videoTable)
                ->select($selectColumns)
                ->orderByDesc('id')
                ->limit(25)
                ->get()
                ->first(function ($item): bool {
                    $label = strtolower(trim((string) ($item->video_title ?? $item->title ?? $item->video_name ?? '')));

                    return str_contains($label, 'mela') || str_contains($label, 'meeting');
                });
        }, $dbErrorMessage);

        if (!is_object($video)) {
            return (object) [
                'type' => 'embed',
                'provider' => 'YouTube',
                'url' => 'https://www.youtube-nocookie.com/embed/gR2MbJz9mPc?rel=0',
                'title' => 'Mela Meeting Assistant Demo',
            ];
        }

        $sourceUrl = trim((string) ($video->url ?? ''));
        if (preg_match('/<iframe\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $sourceUrl, $matches)) {
            $sourceUrl = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        if (!filter_var($sourceUrl, FILTER_VALIDATE_URL) || !in_array(parse_url($sourceUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        $title = trim((string) ($video->video_title ?? $video->title ?? $video->video_name ?? 'Mela Meeting Assistant Demo'));
        $youtubeId = $this->extractYouTubeId($sourceUrl);
        if ($youtubeId !== '') {
            return (object) [
                'type' => 'embed',
                'provider' => 'YouTube',
                'url' => 'https://www.youtube-nocookie.com/embed/'.$youtubeId.'?rel=0',
                'title' => $title,
            ];
        }

        if (preg_match('~vimeo\.com/(?:video/)?([0-9]+)~i', $sourceUrl, $matches)) {
            return (object) [
                'type' => 'embed',
                'provider' => 'Vimeo',
                'url' => 'https://player.vimeo.com/video/'.$matches[1],
                'title' => $title,
            ];
        }

        $path = strtolower((string) parse_url($sourceUrl, PHP_URL_PATH));
        if (preg_match('/\.(mp4|webm|ogg)$/', $path)) {
            return (object) [
                'type' => 'video',
                'provider' => 'Video',
                'url' => $sourceUrl,
                'title' => $title,
            ];
        }

        return (object) [
            'type' => 'embed',
            'provider' => str_contains(strtolower((string) parse_url($sourceUrl, PHP_URL_HOST)), 'sharepoint')
                || str_contains(strtolower((string) parse_url($sourceUrl, PHP_URL_HOST)), 'onedrive') ? 'Microsoft 365' : 'Video',
            'url' => $sourceUrl,
            'title' => $title,
        ];
    }

    private function safeDb(callable $callback, ?string &$dbErrorMessage = null)
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            $dbErrorMessage = 'We are temporarily unable to load this content. Please try again in a few moments.';
            Log::warning('Database unavailable', ['error' => $e->getMessage()]);
            return collect();
        }
    }

    private function defaultCoreValues()
    {
        return collect([
            (object) [
                'title' => 'Integrity',
                'body' => 'We operate with transparency, honesty, and accountability in every engagement.',
                'icon' => 'ui-check',
            ],
            (object) [
                'title' => 'Innovation',
                'body' => 'We continuously adopt modern technologies and practical ideas to solve business challenges.',
                'icon' => 'light-bulb',
            ],
            (object) [
                'title' => 'Customer Success',
                'body' => 'We align every solution to measurable client outcomes and long-term value.',
                'icon' => 'users-alt-5',
            ],
        ]);
    }

    private function defaultPortfolioItems()
    {
        return collect([
            (object) [
                'title' => 'Mela - Your AI CoPilot',
                'category' => 'AI & Machine Learning',
                'short_description' => "Mela represents Armely's AI experience for demonstrating how intelligent copilots and automation can be embedded into modern business workflows.",
                'long_description' => 'It showcases practical delivery patterns from Copilot Studio use cases to Azure OpenAI and enterprise AI governance.',
                'features' => [
                    'Copilot Studio development',
                    'Retrieval-Augmented Generation (RAG)',
                    'Natural Language Processing (NLP)',
                    'AI governance and security',
                    'Azure OpenAI integration',
                ],
                'logo_url' => asset('images/logo/mela-logo.jpg'),
                'cta_label' => 'Explore Mela',
                'cta_url' => '/mela-ai',
            ],
            (object) [
                'title' => 'Step & Sip - Data-Driven Coffee',
                'category' => 'Data Analytics & BI',
                'short_description' => "Step & Sip represents Armely's analytics experience, showing how modern retail operations can be improved through connected insights and automation.",
                'long_description' => 'We demonstrate how coffee and data blend through real-time insights powered by Microsoft Fabric and Power Platform.',
                'features' => [
                    'Microsoft Fabric Lakehouse architecture',
                    'Power BI dashboards and insights',
                    'Customer segmentation and behavior',
                    'Inventory and sales forecasting',
                    'Workflow automation with Power Automate',
                ],
                'logo_url' => asset('images/logo/logo-step.png'),
                'cta_label' => 'Visit Experience',
                'cta_url' => '/store',
            ],
        ]);
    }

    private function extractYouTubeId(string $html): string
    {
        if (preg_match('/src="([^"]+)"/', $html, $matches)) {
            $html = $matches[1];
        }

        $pattern = '/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/\s]{11})/';
        if (preg_match($pattern, $html, $matches)) {
            return $matches[1];
        }

        return '';
    }

    private function verifyRecaptcha(string $token): bool
    {
        // Log the token length for debugging
        Log::debug('reCAPTCHA verification attempt', [
            'token_length' => strlen($token),
            'token_empty' => empty($token),
        ]);

        // Opt-in bypass for debugging/local scenarios
        if (config('services.recaptcha.bypass', false)) {
            Log::warning('reCAPTCHA bypass enabled via RECAPTCHA_BYPASS. Skipping verification.');
            return true;
        }

        $secret = config('services.recaptcha.secret_key');

        // If no secret key is configured, skip verification (for testing/development)
        if (!$secret) {
            Log::warning('reCAPTCHA secret key not configured. Skipping verification.');
            return true; // Allow form submission for testing
        }

        // Validate token is not empty
        if (empty($token)) {
            Log::error('reCAPTCHA token is empty', [
                'request_ip' => request()->ip(),
            ]);
            return false;
        }

        try {
            $response = Http::timeout(10)->asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => request()->ip(),
            ]);

            $responseData = $response->json();
            $success = $response->ok() && ($responseData['success'] === true);
            
            Log::info('reCAPTCHA verification response', [
                'success' => $success,
                'score' => $responseData['score'] ?? null,
                'action' => $responseData['action'] ?? null,
                'challenge_ts' => $responseData['challenge_ts'] ?? null,
                'hostname' => $responseData['hostname'] ?? null,
                'error-codes' => $responseData['error-codes'] ?? [],
                'request_ip' => request()->ip(),
            ]);
            
            if (!$success) {
                Log::warning('reCAPTCHA verification failed', [
                    'full_response' => $responseData,
                    'token_length' => strlen($token),
                    'status_code' => $response->status(),
                ]);
            }

            return $success;
        } catch (\Exception $e) {
            Log::error('reCAPTCHA verification exception', [
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'token_length' => strlen($token),
            ]);
            return false;
        }
    }

    private function notifyViaGraph(string $name, string $email, string $message, string $organization, string $phone, string $subject = ''): void
    {
        $tenantId = env('AZURE_TENANT_ID');
        $clientId = env('AZURE_CLIENT_ID');
        $clientSecret = env('AZURE_CLIENT_SECRET');
        $fromEmail = AzureMailService::outboundFromEmail();
        $adminEmail = env('ADMIN_EMAIL', $fromEmail);
        $replyTo = AzureMailService::graphReplyToRecipients();

        if (!$tenantId || !$clientId || !$clientSecret || !$fromEmail) {
            Log::warning('Graph email not sent: missing env configuration.');
            return;
        }

        $adminEmails = collect([$adminEmail, 'ask.me@armely.com', 'info@armely.com']);
        if (Schema::hasTable('admin') && Schema::hasColumn('admin', 'email')) {
            $adminQuery = DB::table('admin')->whereNotNull('email');
            if (Schema::hasColumn('admin', 'status')) {
                $adminQuery->whereRaw('LOWER(status) = ?', ['active']);
            }
            $adminEmails = $adminEmails->merge($adminQuery->pluck('email'));
        }

        $adminRecipients = $adminEmails
            ->map(fn ($adminAddress) => AzureMailService::normalizeEmail((string) $adminAddress))
            ->filter(fn ($adminAddress) => AzureMailService::isDeliverableEmail($adminAddress))
            ->unique()
            ->values()
            ->map(fn ($adminAddress) => ['emailAddress' => ['address' => $adminAddress]])
            ->all();

        if ($adminRecipients === []) {
            Log::warning('Graph contact notification skipped: no deliverable admin recipients.');
            return;
        }

        try {
            $tokenResponse = Http::asForm()->post("https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token", [
                'client_id' => $clientId,
                'scope' => 'https://graph.microsoft.com/.default',
                'client_secret' => $clientSecret,
                'grant_type' => 'client_credentials',
            ]);

            if (!$tokenResponse->ok()) {
                Log::error('Graph token request failed', ['response' => $tokenResponse->body()]);
                return;
            }

            $accessToken = $tokenResponse->json('access_token');
            if (!$accessToken) {
                Log::error('Graph token missing access_token', ['response' => $tokenResponse->json()]);
                return;
            }

            // Admin notification
            $adminBody = view('emails.contact.admin-notification', [
                'name' => $name,
                'email' => $email,
                'organization' => $organization,
                'phone' => $phone,
                'subject' => $subject,
                'message' => $message,
            ])->render();

            $adminPayload = [
                'message' => [
                    'subject' => 'New contact form submission: ' . ($subject ?: 'No subject'),
                    'body' => [
                        'contentType' => 'HTML',
                        'content' => $adminBody,
                    ],
                    'toRecipients' => $adminRecipients,
                ],
                'saveToSentItems' => true,
            ];

            if ($replyTo !== []) {
                $adminPayload['message']['replyTo'] = $replyTo;
            }

            $adminResponse = Http::withToken($accessToken)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post("https://graph.microsoft.com/v1.0/users/{$fromEmail}/sendMail", $adminPayload);
            if (!$adminResponse->successful()) {
                Log::error('Contact admin notification failed', [
                    'status' => $adminResponse->status(),
                    'response' => $adminResponse->body(),
                ]);
            }

            // User confirmation
            $userBody = view('emails.contact.user-confirmation', [
                'name' => $name,
                'message' => $message,
            ])->render();

            $userPayload = [
                'message' => [
                    'subject' => str_contains(strtolower($subject), 'mela')
                        ? 'We received your Mela Meeting Assistant request'
                        : 'Thanks for contacting Armely',
                    'body' => [
                        'contentType' => 'HTML',
                        'content' => $userBody,
                    ],
                    'toRecipients' => [
                        ['emailAddress' => ['address' => $email]],
                    ],
                ],
                'saveToSentItems' => true,
            ];

            if ($replyTo !== []) {
                $userPayload['message']['replyTo'] = $replyTo;
            }

            if (AzureMailService::isDeliverableEmail($email)) {
                $userResponse = Http::withToken($accessToken)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post("https://graph.microsoft.com/v1.0/users/{$fromEmail}/sendMail", $userPayload);
                if (!$userResponse->successful()) {
                    Log::error('Contact user confirmation failed', [
                        'status' => $userResponse->status(),
                        'response' => $userResponse->body(),
                        'email' => $email,
                    ]);
                }
            } else {
                Log::warning('Contact user confirmation email skipped: undeliverable address', ['email' => $email]);
            }
        } catch (\Throwable $e) {
            Log::error('Graph email send failed', ['error' => $e->getMessage()]);
        }
    }

    private function notifyConsultationViaGraph(string $name, string $email, string $organization, string $phone, string $serviceType, string $message): void
    {
        $tenantId = env('AZURE_TENANT_ID');
        $clientId = env('AZURE_CLIENT_ID');
        $clientSecret = env('AZURE_CLIENT_SECRET');
        $fromEmail = AzureMailService::outboundFromEmail();
        $adminEmail = env('ADMIN_EMAIL', $fromEmail);
        $replyTo = AzureMailService::graphReplyToRecipients();

        if (!$tenantId || !$clientId || !$clientSecret || !$fromEmail) {
            Log::warning('Consultation email not sent: missing env configuration.');
            return;
        }

        $adminEmails = collect([$adminEmail, 'ask.me@armely.com', 'info@armely.com']);
        if (Schema::hasTable('admin') && Schema::hasColumn('admin', 'email')) {
            $adminQuery = DB::table('admin')->whereNotNull('email');

            if (Schema::hasColumn('admin', 'status')) {
                $adminQuery->whereRaw('LOWER(status) = ?', ['active']);
            }

            $adminEmails = $adminEmails->merge($adminQuery->pluck('email'));
        }

        $adminRecipients = $adminEmails
            ->map(fn ($adminAddress) => AzureMailService::normalizeEmail((string) $adminAddress))
            ->filter(fn ($adminAddress) => AzureMailService::isDeliverableEmail($adminAddress))
            ->unique()
            ->values()
            ->map(fn ($adminAddress) => ['emailAddress' => ['address' => $adminAddress]])
            ->all();

        if ($adminRecipients === []) {
            Log::warning('Consultation email not sent: no deliverable admin recipients.');
            return;
        }

        try {
            $tokenResponse = Http::asForm()->post("https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token", [
                'client_id' => $clientId,
                'scope' => 'https://graph.microsoft.com/.default',
                'client_secret' => $clientSecret,
                'grant_type' => 'client_credentials',
            ]);

            if (!$tokenResponse->ok()) {
                Log::error('Consultation Graph token request failed', ['response' => $tokenResponse->body()]);
                return;
            }

            $accessToken = $tokenResponse->json('access_token');
            if (!$accessToken) {
                Log::error('Consultation Graph token missing access_token', ['response' => $tokenResponse->json()]);
                return;
            }

            $adminBody = view('emails.consultation.admin-notification', [
                'name' => $name,
                'email' => $email,
                'organization' => $organization,
                'phone' => $phone,
                'serviceType' => $serviceType,
                'message' => $message,
            ])->render();

            $adminPayload = [
                'message' => [
                    'subject' => 'New consultation request: ' . $serviceType,
                    'body' => [
                        'contentType' => 'HTML',
                        'content' => $adminBody,
                    ],
                    'toRecipients' => $adminRecipients,
                ],
                'saveToSentItems' => true,
            ];

            if ($replyTo !== []) {
                $adminPayload['message']['replyTo'] = $replyTo;
            }

            $adminResponse = Http::withToken($accessToken)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post("https://graph.microsoft.com/v1.0/users/{$fromEmail}/sendMail", $adminPayload);
            if (!$adminResponse->successful()) {
                Log::error('Consultation admin notification failed', [
                    'status' => $adminResponse->status(),
                    'response' => $adminResponse->body(),
                ]);
            }

            $userBody = view('emails.consultation.user-confirmation', [
                'name' => $name,
                'serviceType' => $serviceType,
                'message' => $message,
            ])->render();

            $userPayload = [
                'message' => [
                    'subject' => 'Thanks for reaching out to Armely',
                    'body' => [
                        'contentType' => 'HTML',
                        'content' => $userBody,
                    ],
                    'toRecipients' => [
                        ['emailAddress' => ['address' => $email]],
                    ],
                ],
                'saveToSentItems' => true,
            ];

            if ($replyTo !== []) {
                $userPayload['message']['replyTo'] = $replyTo;
            }

            if (AzureMailService::isDeliverableEmail($email)) {
                $userResponse = Http::withToken($accessToken)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post("https://graph.microsoft.com/v1.0/users/{$fromEmail}/sendMail", $userPayload);
                if (!$userResponse->successful()) {
                    Log::error('Consultation user confirmation failed', [
                        'status' => $userResponse->status(),
                        'response' => $userResponse->body(),
                        'email' => $email,
                    ]);
                }
            } else {
                Log::warning('Consultation user confirmation email skipped: undeliverable address', ['email' => $email]);
            }
        } catch (\Throwable $e) {
            Log::error('Consultation Graph email send failed', ['error' => $e->getMessage()]);
        }
    }

    private function notifyJobApplicationViaGraph(array $payload, ?string $cvUrl = null): void
    {
        $tenantId = env('AZURE_TENANT_ID');
        $clientId = env('AZURE_CLIENT_ID');
        $clientSecret = env('AZURE_CLIENT_SECRET');
        $fromEmail = AzureMailService::outboundFromEmail();
        $replyTo = AzureMailService::graphReplyToRecipients();

        if (!$tenantId || !$clientId || !$clientSecret || !$fromEmail) {
            Log::warning('Job application email not sent: missing env configuration.');
            return;
        }

        $adminRecipients = collect(app(\App\Services\NewsletterNotificationService::class)->adminRecipientEmails())
            ->map(fn ($adminAddress) => ['emailAddress' => ['address' => $adminAddress]])
            ->all();

        if ($adminRecipients === []) {
            Log::warning('Job application admin email skipped: no deliverable admin recipients.');
            return;
        }

        try {
            $tokenResponse = Http::asForm()->post("https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token", [
                'client_id' => $clientId,
                'scope' => 'https://graph.microsoft.com/.default',
                'client_secret' => $clientSecret,
                'grant_type' => 'client_credentials',
            ]);

            if (!$tokenResponse->ok()) {
                Log::error('Job application Graph token request failed', ['response' => $tokenResponse->body()]);
                return;
            }

            $accessToken = $tokenResponse->json('access_token');
            if (!$accessToken) {
                Log::error('Job application Graph token missing access_token', ['response' => $tokenResponse->json()]);
                return;
            }

            $jobType = $payload['type'] ?? ($payload['role'] ?? 'Not specified');
            $jobId = $payload['job_id'] ?? 'Not specified';

            // Ensure the CV URL is accessible (full URL with correct path)
            $cvUrlForEmail = $cvUrl;
            if ($cvUrl && !str_starts_with($cvUrl, 'http')) {
                // If it's a relative URL, ensure it's properly formatted
                $cvUrlForEmail = rtrim(env('APP_URL', 'https://armely.com'), '/') . '/' . ltrim($cvUrl, '/');
            }
            
            $adminBody = view('emails.jobs.admin-application-notification', [
                'name' => (string) ($payload['name'] ?? ''),
                'email' => (string) ($payload['email'] ?? ''),
                'phone' => (string) ($payload['phone'] ?? ''),
                'city' => (string) ($payload['city'] ?? ''),
                'address' => (string) ($payload['address'] ?? ''),
                'state' => (string) ($payload['state'] ?? ''),
                'zip' => (string) ($payload['zip'] ?? ''),
                'jobType' => (string) $jobType,
                'position' => (string) ($payload['position'] ?? ''),
                'jobId' => (string) $jobId,
                'cvUrl' => (string) ($cvUrlForEmail ?? ''),
            ])->render();

            $adminPayload = [
                'message' => [
                    'subject' => 'New Job Application: ' . ($payload['position'] ?? 'Unknown Position'),
                    'body' => [
                        'contentType' => 'HTML',
                        'content' => $adminBody,
                    ],
                    'toRecipients' => $adminRecipients,
                ],
                'saveToSentItems' => true,
            ];

            if ($replyTo !== []) {
                $adminPayload['message']['replyTo'] = $replyTo;
            }

            $adminResponse = Http::withToken($accessToken)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post("https://graph.microsoft.com/v1.0/users/{$fromEmail}/sendMail", $adminPayload);
            if (!$adminResponse->successful()) {
                Log::error('Job application admin notification failed', [
                    'status' => $adminResponse->status(),
                    'response' => $adminResponse->body(),
                ]);
            }

            $userBody = view('emails.jobs.user-application-confirmation', [
                'name' => (string) ($payload['name'] ?? 'Candidate'),
                'position' => (string) ($payload['position'] ?? 'the selected role'),
                'jobId' => (string) $jobId,
            ])->render();

            $userPayload = [
                'message' => [
                    'subject' => 'Your Job Application at Armely',
                    'body' => [
                        'contentType' => 'HTML',
                        'content' => $userBody,
                    ],
                    'toRecipients' => [
                        ['emailAddress' => ['address' => $payload['email']]],
                    ],
                ],
                'saveToSentItems' => true,
            ];

            if ($replyTo !== []) {
                $userPayload['message']['replyTo'] = $replyTo;
            }

            if (AzureMailService::isDeliverableEmail((string) ($payload['email'] ?? ''))) {
                $userResponse = Http::withToken($accessToken)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post("https://graph.microsoft.com/v1.0/users/{$fromEmail}/sendMail", $userPayload);
                if (!$userResponse->successful()) {
                    Log::error('Job application user confirmation failed', [
                        'status' => $userResponse->status(),
                        'response' => $userResponse->body(),
                        'email' => $payload['email'] ?? null,
                    ]);
                }
            } else {
                Log::warning('Job application user confirmation email skipped: undeliverable address', [
                    'email' => $payload['email'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Job application Graph email send failed', ['error' => $e->getMessage()]);
        }
    }
}
