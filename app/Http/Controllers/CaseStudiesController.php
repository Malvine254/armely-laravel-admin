<?php

namespace App\Http\Controllers;

use App\Services\AzureMailService;
use App\Services\SecurityEventRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CaseStudiesController extends Controller
{
    public function index(Request $request)
    {
        $requestedIndustry = (string) $request->query('case_industry', $request->query('industry', ''));
        $selectedIndustry = $this->normalizedIndustryKey($requestedIndustry)
            ?? Str::slug(Str::lower($requestedIndustry));

        $caseStudies = $this->allCaseStudies($request)->map(function ($caseStudy) {
            $caseStudy->preview = $this->makePreviewText((string) ($caseStudy->body ?? ''), 120);
            $caseStudy->slug = $this->caseStudySlug($caseStudy);
            $caseStudy->industry_filter = $this->inferIndustryFilter($caseStudy);
            $caseStudy->technology_filters = $this->inferTechnologyFilters($caseStudy);
            $caseStudy->technology_label = $this->topicFilters()[$caseStudy->technology_filters[0] ?? ''] ?? 'Microsoft Platform';
            $caseStudy->outcome_tag = $this->caseStudyOutcomeTag($caseStudy);
            $caseStudy->results = $this->caseStudyResults($caseStudy);

            return $caseStudy;
        })->values();

        $whitePapers = $this->allWhitePapers($request)->map(function ($paper) {
            $paper->preview = $this->makePreviewText((string) ($paper->body ?? ''), 120);
            $paper->slug = $this->resourceSlug($paper);

            return $paper;
        })->values();

        // Intro stats describe the whole library, not the current filter selection.
        $hasCaseFilter = $request->filled('case_industry') || $request->filled('industry')
            || $request->filled('case_topic') || $request->filled('topic');
        $libraryStudies = $hasCaseFilter
            ? $this->allCaseStudies(Request::create('/case-studies', 'GET'))->map(function ($caseStudy) {
                $caseStudy->industry_filter = $this->inferIndustryFilter($caseStudy);
                $caseStudy->technology_filters = $this->inferTechnologyFilters($caseStudy);
                return $caseStudy;
            })
            : $caseStudies;
        $libraryStats = [
            'case_studies' => $libraryStudies->count(),
            'white_papers' => $request->filled('white_topic')
                ? $this->allWhitePapers(Request::create('/case-studies', 'GET'))->count()
                : $whitePapers->count(),
            'industries' => $libraryStudies->pluck('industry_filter')->filter()->unique()->count(),
            'technologies' => $libraryStudies->flatMap(fn ($c) => (array) ($c->technology_filters ?? []))->filter()->unique()->count(),
        ];

        // Only offer filters that lead somewhere: drop technologies/categories with zero
        // matching items (the selected one is always kept so it can be cleared).
        $optionCounts = $this->filterOptionCounts();
        $selectedTopicKey = (string) $request->query('case_topic', $request->query('topic', ''));
        $selectedWhiteTopicKey = (string) $request->query('white_topic', '');
        $keepNonEmpty = static function (array $filters, array $counts, string $selected): array {
            return array_filter(
                $filters,
                static fn ($label, $key) => ($counts[$key] ?? 0) > 0 || $key === $selected,
                ARRAY_FILTER_USE_BOTH
            );
        };

        return view('case-studies.index', [
            'libraryStats' => $libraryStats,
            'filterCounts' => $optionCounts,
            'caseTopicFilters' => $keepNonEmpty($this->topicFilters(), $optionCounts['case_topics'], $selectedTopicKey),
            'caseIndustryFilters' => $keepNonEmpty($this->industryFilters(), $optionCounts['case_industries'], $selectedIndustry),
            'whiteTopicFilters' => $keepNonEmpty($this->topicFilters(), $optionCounts['white_topics'], $selectedWhiteTopicKey),
            'caseStudies' => $caseStudies,
            'whitePapers' => $whitePapers,
            'recaptchaSiteKey' => config('services.recaptcha.site_key', ''),
            'selectedIndustry' => $selectedIndustry,
            'selectedTopic' => (string) $request->query('case_topic', $request->query('topic', '')),
            'selectedWhiteTopic' => (string) $request->query('white_topic', ''),
            'industryFilters' => $this->industryFilters(),
            'topicFilters' => $this->topicFilters(),
            'portfolioStats' => $this->portfolioStats(),
        ]);
    }

    public function showCaseStudy(Request $request, string $slug)
    {
        $caseStudy = $this->findCaseStudyBySlug($slug);
        if (!$caseStudy) {
            abort(404);
        }

        $caseStudy->preview = $this->caseStudyLeadParagraph($caseStudy)
            ?: $this->makePreviewText((string) ($caseStudy->body ?? ''), 260);
        $caseStudy->slug = $this->caseStudySlug($caseStudy);
        $caseStudy->display_title = $this->caseStudyDisplayTitle($caseStudy);
        $caseStudy->industry_filter = $this->inferIndustryFilter($caseStudy);
        $caseStudy->technology_filters = $this->inferTechnologyFilters($caseStudy);
        $caseStudy->technology_label = $this->topicFilters()[$caseStudy->technology_filters[0] ?? ''] ?? 'Microsoft Platform';
        $caseStudy->outcome_tag = $this->caseStudyOutcomeTag($caseStudy);
        $caseStudy->pdf_preview_has_attachment = $this->caseStudyHasAttachment($caseStudy);
        $caseStudy->pdf_preview_url = $this->caseStudyPreviewUrl($caseStudy);
        // Free preview must only ever expose the one-pager asset, never the gated full PDF.
        $caseStudy->preview_source_url = $this->caseStudyOnePagerPreviewUrl($caseStudy);
        // Resolve the raw one-pager source: authored content first, then the existing
        // case-study body as a temporary fallback for older records.
        $rawOnePager = trim((string) ($caseStudy->one_pager_content ?? ''));
        if ($rawOnePager === '') {
            $rawOnePager = trim((string) ($caseStudy->body ?? ''));
        }

        // The structured one-pager format renders the full document design; anything
        // else renders as sanitized HTML/prose. No PDF text extraction is involved.
        $caseStudy->one_pager_document = $this->buildOnePagerDocument($rawOnePager);
        $caseStudy->one_pager_content = empty($caseStudy->one_pager_document)
            ? $this->sanitizeOnePagerContentForDisplay($rawOnePager)
            : '';

        $caseStudy->pdf_preview_text = !empty($caseStudy->one_pager_document)
            ? (string) ($caseStudy->one_pager_document['intro'] ?? $caseStudy->one_pager_document['headline'] ?? '')
            : $this->makePreviewText($caseStudy->one_pager_content, 8000);
        $caseStudy->pdf_preview_sections = [];
        $caseStudy->pdf_preview_paragraphs = [];
        $caseStudy->results = $this->caseStudyResults($caseStudy);
        $caseStudy->services = $this->caseStudyServices($caseStudy);
        $caseStudy->hero_copy = $this->caseStudyHeroCopy($caseStudy);

        return view('case-studies.show', [
            'caseStudy' => $caseStudy,
            'relatedCaseStudies' => $this->relatedCaseStudies($caseStudy),
            'recaptchaSiteKey' => config('services.recaptcha.site_key', ''),
            'metaDescription' => $this->caseStudyMetaDescription($caseStudy),
        ]);
    }

    public function showResource(Request $request, string $slug)
    {
        // A white paper uploaded in admin wins over a built-in sample with the same slug.
        $paper = $this->findWhitePaperBySlug($slug) ?? $this->staticResourceBySlug($slug);
        if (!$paper) {
            abort(404);
        }

        $paper->preview = $this->makePreviewText((string) ($paper->body ?? $paper->preview ?? ''), 320);
        $paper->slug = $slug;
        $paper->pdf_preview_url = $this->whitePaperPreviewUrl($paper);
        $caseStudyViewModel = $this->whitePaperCaseStudyViewModel($paper);

        return view('case-studies.show', [
            'caseStudy' => $caseStudyViewModel,
            'relatedCaseStudies' => collect(),
            'recaptchaSiteKey' => config('services.recaptcha.site_key', ''),
            'metaDescription' => (string) ($paper->meta_description ?? $this->whitePaperMetaDescription($paper)),
            'isWhitePaperPage' => true,
            'detailRequestAction' => route('case-studies.lead.submit'),
            'detailLeadInterest' => 'white-papers',
            'detailLeadIdField' => 'white_paper_id',
            'detailLeadIdValue' => $paper->id ?? null,
        ]);
    }

    public function submitLead(Request $request)
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', $this->emailValidationRule(), 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^\+?[0-9][0-9\s().-]{6,19}$/'],
            'organization' => ['nullable', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:120'],
            'interest' => ['required', 'in:case-studies,white-papers,both'],
            'message' => ['nullable', 'string'],
            'website' => ['nullable', 'string', 'max:255'],
            'requested_resource' => ['nullable', 'string', 'max:255'],
            'case_study_id' => ['nullable', 'integer'],
            'white_paper_id' => ['nullable', 'integer'],
            'g-recaptcha-response' => ['required', 'string'],
        ];

        if ($this->isTableQueryable('industry_listings')) {
            $rules['case_study_id'][] = 'exists:industry_listings,id';
        }

        if ($this->isTableQueryable('white_paper')) {
            $rules['white_paper_id'][] = 'exists:white_paper,id';
        }

        $data = $request->validate($rules, [
            'name.required' => 'Name is required.',
            'email.required' => 'Email is required.',
            'email.email' => 'Please enter a valid work email with a valid domain.',
            'phone.regex' => 'Please enter a valid phone number.',
            'interest.required' => 'Please select what you are interested in.',
            'g-recaptcha-response.required' => 'Please verify that you are not a robot.',
        ]);

        if (!empty($data['website'])) {
            return $this->leadErrorResponse($request, ['form' => ['Spam detected.']]);
        }

        if (!$this->verifyRecaptcha($data['g-recaptcha-response'])) {
            app(SecurityEventRecorder::class)->recordCaptchaFailure($request, $data['email'], 'case-study');
            return $this->leadErrorResponse($request, ['captcha' => ['reCAPTCHA verification failed. Please try again.']]);
        }

        $normalizedEmail = strtolower(trim((string) ($data['email'] ?? '')));
        if (!$this->isDeliverableEmail($normalizedEmail)) {
            return $this->leadErrorResponse($request, ['email' => ['Please provide a valid business email that can receive messages.']]);
        }

        $downloadDetails = $this->buildDownloadDetails($data, $normalizedEmail);
        if ($downloadDetails === null) {
            return $this->leadErrorResponse($request, ['resource' => ['The requested resource is unavailable. Please choose another resource.']]);
        }

        $interestLabel = match ($data['interest']) {
            'case-studies' => 'Case Studies',
            'white-papers' => 'White Papers',
            default => 'Case Studies & White Papers',
        };

        $notes = trim((string) ($data['message'] ?? ''));
        $subject = 'Case Studies & White Papers Request';

        $composedMessage =
            "Interest: {$interestLabel}\n" .
            "Requested Resource: " . ($data['requested_resource'] ?? 'N/A') . "\n" .
            "Requested Case Study ID: " . ($data['case_study_id'] ?? 'N/A') . "\n" .
            "Requested White Paper ID: " . ($data['white_paper_id'] ?? 'N/A') . "\n" .
            "Job Title: " . ($data['job_title'] ?? '') . "\n" .
            "Country/Region: " . ($data['country'] ?? '') . "\n" .
            "Lead Source: Case Studies Modal\n\n" .
            "Additional Notes:\n" . ($notes !== '' ? $notes : 'N/A');

        DB::table('case_study_lead_requests')->insert([
            'name' => $data['name'],
            'email' => $normalizedEmail,
            'phone' => $data['phone'] ?? '',
            'organization' => $data['organization'] ?? '',
            'job_title' => $data['job_title'] ?? null,
            'country' => $data['country'] ?? null,
            'interest' => $data['interest'],
            'requested_resource' => $data['requested_resource'] ?? null,
            'case_study_id' => $data['case_study_id'] ?? null,
            'white_paper_id' => $data['white_paper_id'] ?? null,
            'message' => $notes !== '' ? $notes : null,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 1000),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contacts')->insert([
            'name' => $data['name'],
            'email' => $normalizedEmail,
            'organization' => $data['organization'] ?? '',
            'phone' => $data['phone'] ?? '',
            'message' => $composedMessage,
            'subject' => $subject,
            'sent_date' => now()->format('Y-m-d H:i:s'),
        ]);

        $emailSent = $this->sendCaseStudyLeadEmail([
            'name' => $data['name'],
            'email' => $normalizedEmail,
            'phone' => $data['phone'] ?? '',
            'organization' => $data['organization'] ?? '',
            'job_title' => $data['job_title'] ?? '',
            'country' => $data['country'] ?? '',
            'interest' => $interestLabel,
            'requested_resource' => $data['requested_resource'] ?? '',
            'case_study_id' => (string) ($data['case_study_id'] ?? ''),
            'white_paper_id' => (string) ($data['white_paper_id'] ?? ''),
            'message' => $notes,
            'resource_title' => $downloadDetails['resource_title'],
            'resource_type_label' => $downloadDetails['resource_type_label'],
            'download_url' => $downloadDetails['download_url'],
            'expires_at' => $downloadDetails['expires_at'],
        ]);

        $message = $emailSent
            ? 'Thanks! Your secure download link has been sent by email. It expires in 24 hours.'
            : 'Request received. We could not confirm email delivery right now, so use the secure link below. It expires in 24 hours.';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'email_sent' => $emailSent,
                'download_url' => $downloadDetails['download_url'],
                'expires_at' => $downloadDetails['expires_at'],
            ]);
        }

        return back()->with('status', $message);
    }

    public function accessCaseStudy(Request $request, int $caseStudy)
    {
        if ($normalized = $this->normalizeAmpEncodedSignatureQuery($request)) {
            return redirect()->to($normalized);
        }

        if (!$request->hasValidSignature() && !$request->hasValidRelativeSignature()) {
            return redirect()->route('case-studies.index')
                ->withErrors(['access' => 'This download link is invalid or has expired. Please request a new one.']);
        }

        if (!$this->isTableQueryable('industry_listings')) {
            return redirect()->route('case-studies.index')
                ->withErrors(['access' => 'Case studies are temporarily unavailable.']);
        }

        $inlinePreview = $request->boolean('preview');

        $query = DB::table('industry_listings')
            ->select('id', 'pdf_url')
            ->where('id', $caseStudy);

        if ($this->safeHasColumn('industry_listings', 'pdf')) {
            $query->addSelect('pdf');
        }

        $item = $query->first();

        if (!$item || $this->caseStudyPdfValue($item) === '') {
            Log::warning('Case study secure access failed: missing record or pdf_url', [
                'case_study_id' => $caseStudy,
            ]);

            return redirect()->route('case-studies.index')
                ->withErrors(['access' => 'This file could not be located. Please request a new secure download link.']);
        }

        $pdfUrl = $this->caseStudyPdfValue($item);
        if (str_starts_with($pdfUrl, 'http://') || str_starts_with($pdfUrl, 'https://')) {
            return $this->downloadRemotePdf($pdfUrl, 'case-study-' . $caseStudy . '.pdf', $inlinePreview);
        }

        $fileName = basename($pdfUrl);
        $candidatePaths = [
            storage_path('app/private/case_docs/' . $fileName),
            public_path('case_docs/' . $fileName),
            // Backward compatibility for older uploads saved under /public/admin/case_docs.
            public_path('admin/case_docs/' . $fileName),
            // Support values already containing relative folders.
            public_path(ltrim($pdfUrl, '/')),
        ];

        foreach ($candidatePaths as $path) {
            if (is_file($path)) {
                return $inlinePreview
                    ? response()->file($path, [
                        'Content-Type' => 'application/pdf',
                    ])
                    : response()->download($path, $fileName, [
                        'Content-Type' => 'application/pdf',
                    ]);
            }
        }

        Log::warning('Case study secure access failed: file not found in any known path', [
            'case_study_id' => $caseStudy,
            'pdf_url' => $pdfUrl,
            'resolved_file' => $fileName,
        ]);

        return redirect()->route('case-studies.index')
            ->withErrors(['access' => 'This file could not be located. Please request a new secure download link.']);
    }

    public function legacyCaseDoc(Request $request, string $file)
    {
        if ($redirect = $this->legacyAdminDocument($request, $file, false)) {
            return $redirect;
        }

        return redirect()->route('case-studies.index')
            ->withErrors(['access' => 'Direct document links are disabled. Please request a secure download link from the form.']);
    }

    public function accessWhitePaper(Request $request, int $paper)
    {
        if ($normalized = $this->normalizeAmpEncodedSignatureQuery($request)) {
            return redirect()->to($normalized);
        }

        if (!$request->hasValidSignature() && !$request->hasValidRelativeSignature()) {
            return redirect()->route('case-studies.index')
                ->withErrors(['access' => 'This download link is invalid or has expired. Please request a new one.']);
        }

        if (!$this->isTableQueryable('white_paper')) {
            return redirect()->route('case-studies.index')
                ->withErrors(['access' => 'White papers are temporarily unavailable.']);
        }

        $selectColumns = ['id'];
        if (Schema::hasColumn('white_paper', 'pdf')) {
            $selectColumns[] = 'pdf';
        }
        if (Schema::hasColumn('white_paper', 'pdf_url')) {
            $selectColumns[] = 'pdf_url';
        }

        $item = DB::table('white_paper')
            ->select($selectColumns)
            ->where('id', $paper)
            ->first();

        $pdfValue = $item ? $this->whitePaperPdfValue($item) : '';
        if (!$item || $pdfValue === '') {
            Log::warning('White paper secure access failed: missing record or pdf', [
                'white_paper_id' => $paper,
            ]);

            return redirect()->route('case-studies.index')
                ->withErrors(['access' => 'This file could not be located. Please request a new secure download link.']);
        }

        $inlinePreview = $request->boolean('preview');
        if (str_starts_with($pdfValue, 'http://') || str_starts_with($pdfValue, 'https://')) {
            return $this->downloadRemotePdf($pdfValue, 'white-paper-' . $paper . '.pdf', $inlinePreview);
        }

        $fileName = basename($pdfValue);
        $candidatePaths = [
            storage_path('app/private/white_paper_docs/' . $fileName),
            public_path('white_paper_docs/' . $fileName),
            // Backward compatibility for older uploads saved under /public/admin/white_paper_docs.
            public_path('admin/white_paper_docs/' . $fileName),
            // Support values already containing relative folders.
            public_path(ltrim($pdfValue, '/')),
        ];

        foreach ($candidatePaths as $path) {
            if (is_file($path)) {
                return $inlinePreview
                    ? response()->file($path, [
                        'Content-Type' => 'application/pdf',
                    ])
                    : response()->download($path, $fileName, [
                        'Content-Type' => 'application/pdf',
                    ]);
            }
        }

        Log::warning('White paper secure access failed: file not found in any known path', [
            'white_paper_id' => $paper,
            'pdf_value' => $pdfValue,
            'resolved_file' => $fileName,
        ]);

        return redirect()->route('case-studies.index')
            ->withErrors(['access' => 'This file could not be located. Please request a new secure download link.']);
    }

    public function legacyWhitePaperDoc(Request $request, string $file)
    {
        if ($redirect = $this->legacyAdminDocument($request, $file, true)) {
            return $redirect;
        }

        return redirect()->route('case-studies.index')
            ->withErrors(['access' => 'Direct document links are disabled. Please request a secure download link from the form.']);
    }

    public function adminCaseStudyDownload(Request $request, int $caseStudy): RedirectResponse
    {
        return $this->adminDocumentLink($request, 'case-studies.access', ['caseStudy' => $caseStudy]);
    }

    public function adminWhitePaperDownload(Request $request, int $paper): RedirectResponse
    {
        return $this->adminDocumentLink($request, 'white-papers.access', ['paper' => $paper]);
    }

    private function adminDocumentLink(Request $request, string $route, array $parameters): RedirectResponse
    {
        if ($request->boolean('preview')) {
            $parameters['preview'] = 1;
        }

        return redirect()->to(url(URL::temporarySignedRoute($route, now()->addHours(24), $parameters, false)));
    }

    private function legacyAdminDocument(Request $request, string $file, bool $whitePaper): ?RedirectResponse
    {
        $admin = Auth::guard('admin')->user();
        if (!$admin || !$admin->isActive()) {
            return null;
        }

        $table = $whitePaper ? 'white_paper' : 'industry_listings';
        abort_unless($this->isTableQueryable($table), 503, 'Resources are temporarily unavailable.');
        $columns = array_values(array_filter(['pdf', 'pdf_url'], fn ($column) => $this->safeHasColumn($table, $column)));
        $records = DB::table($table)->select(array_merge(['id'], $columns))->get();

        foreach ($records as $record) {
            foreach ($columns as $column) {
                $value = trim((string) ($record->{$column} ?? ''));
                if ($value !== '' && ($value === $file || basename($value) === $file)) {
                    return redirect()->route(
                        $whitePaper ? 'admin.white-papers.download' : 'admin.case-studies.download',
                        array_merge($whitePaper ? ['paper' => $record->id] : ['caseStudy' => $record->id], ['preview' => $request->boolean('preview') ? 1 : 0])
                    );
                }
            }
        }

        abort(404, 'This resource file could not be located.');
    }

    private function findCaseStudyBySlug(string $slug): ?object
    {
        if (!$this->isTableQueryable('industry_listings')) {
            return null;
        }

        try {
            $items = DB::table('industry_listings')
                ->select($this->caseStudySelectColumns())
                ->orderByDesc('id')
                ->get();
        } catch (QueryException $e) {
            return null;
        }

        return $items->first(function ($item) use ($slug) {
            return $this->caseStudySlug($item) === $slug || (string) ($item->id ?? '') === $slug;
        });
    }

    private function findWhitePaperBySlug(string $slug): ?object
    {
        if (!$this->isTableQueryable('white_paper')) {
            return null;
        }

        try {
            $items = DB::table('white_paper')
                ->select($this->whitePaperSelectColumns())
                ->orderByDesc('id')
                ->get();
        } catch (QueryException $e) {
            return null;
        }

        return $items->first(function ($item) use ($slug) {
            return $this->resourceSlug($item) === $slug || (string) ($item->id ?? '') === $slug;
        });
    }

    private function caseStudySlug(object $caseStudy): string
    {
        return Str::slug($this->caseStudyDisplayTitle($caseStudy)) ?: 'case-study-' . (string) ($caseStudy->id ?? 'resource');
    }

    private function resourceSlug(object $paper): string
    {
        return (string) ($paper->slug ?? (Str::slug((string) ($paper->title ?? 'resource')) ?: 'resource-' . (string) ($paper->id ?? 'guide')));
    }

    private function caseStudyDisplayTitle(object $caseStudy): string
    {
        $title = trim((string) ($caseStudy->title ?? ''));
        if ($title !== '') {
            return $title;
        }

        $category = trim((string) ($caseStudy->category ?? 'Case Study'));
        return Str::endsWith(Str::lower($category), 'case study') ? $category : $category . ' Case Study';
    }

    private function inferIndustryFilter(object $caseStudy): string
    {
        $category = trim((string) ($caseStudy->category ?? ''));
        if ($category !== '') {
            $normalized = $this->normalizedIndustryKey($category);
            if ($normalized !== null) {
                return $normalized;
            }

            $slug = Str::slug(Str::lower($category));
            if ($slug !== '' && !in_array($slug, ['education', 'high-tech', 'high-tech-consulting', 'power-platform'], true)) {
                return $slug;
            }
        }

        $haystack = Str::lower($this->caseStudyDisplayTitle($caseStudy) . ' ' . (string) ($caseStudy->category ?? '') . ' ' . strip_tags((string) ($caseStudy->body ?? '')));

        foreach ($this->industryFilters() as $key => $label) {
            $terms = match ($key) {
                'healthcare' => ['health', 'healthcare', 'swope', 'unmc', 'patient', 'medical'],
                'energy-oil-gas' => ['energy', 'oil', 'gas', 'utility', 'utilities', 'sage', 'butte'],
                'government-public-sector' => ['government', 'public sector', 'state', 'city', 'county', 'agency', 'municipal', 'plano', 'isd'],
                'legal-social-services' => ['legal', 'social services', 'social service', 'nonprofit', 'community'],
                'transportation-logistics' => ['transportation', 'logistics', 'supply chain', 'fleet', 'shipping', 'freight', 'mhc'],
                'agriculture-cannabis' => ['agriculture', 'agri', 'farming', 'farm', 'cannabis', 'cultivation'],
                'higher-education' => ['higher education', 'university', 'college', 'academic', 'ut dallas'],
                'financial-services' => ['financial services', 'finance', 'banking', 'bank', 'ozk'],
                default => [$label],
            };

            foreach ($terms as $term) {
                if (str_contains($haystack, $term)) {
                    return $key;
                }
            }
        }

        return '';
    }

    private function inferTechnologyFilters(object $caseStudy): array
    {
        $haystack = Str::lower($this->caseStudyDisplayTitle($caseStudy) . ' ' . (string) ($caseStudy->category ?? '') . ' ' . strip_tags((string) ($caseStudy->body ?? '')));
        $matches = [];

        foreach ($this->topicFilters() as $key => $label) {
            $terms = match ($key) {
                'fabric-data' => ['fabric', 'lakehouse', 'onelake', 'warehouse'],
                'power-bi' => ['power bi', 'powerbi'],
                'power-platform' => ['power platform', 'power apps', 'power automate', 'power pages', 'center of excellence'],
                'ai-cognitive-services' => ['cognitive', 'copilot', 'intelligent document', 'document search', 'azure openai'],
                'sharepoint-collaboration' => ['sharepoint', 'teams', 'collaboration', 'intranet'],
                'azure-data-platform' => ['azure'],
                'snowflake' => ['snowflake'],
                'microsoft-access' => ['microsoft access', 'ms access', 'access database'],
                'data-platform-migration' => ['sybase', 'legacy database', 'migration'],
                'blackbaud-raisers-edge-nxt' => ["raiser's edge", 'raisers edge', 'blackbaud'],
                'openinvoice' => ['openinvoice'],
                default => [Str::lower($label)],
            };

            foreach ($terms as $term) {
                if (str_contains($haystack, $term)) {
                    $matches[] = $key;
                    break;
                }
            }
        }

        // An admin-set technology is authoritative: it becomes the primary tag
        // (technology_filters[0]) while the inferred topics still drive filtering.
        $stored = $this->storedTechnologyKey($caseStudy);
        if ($stored !== null) {
            array_unshift($matches, $stored);
            $matches = array_values(array_unique($matches));
        }

        return $matches ?: ['fabric-data'];
    }

    /**
     * The technology key explicitly chosen by an admin, validated against the
     * known topic filters. Returns null when unset or not a recognized key so
     * callers fall back to keyword inference.
     */
    private function storedTechnologyKey(object $caseStudy): ?string
    {
        $value = Str::lower(trim((string) ($caseStudy->technology ?? '')));
        if ($value === '') {
            return null;
        }

        return array_key_exists($value, $this->topicFilters()) ? $value : null;
    }

    private function caseStudyResults(object $caseStudy): array
    {
        $industry = $this->inferIndustryFilter($caseStudy);
        $topics = $this->inferTechnologyFilters($caseStudy);

        $results = [
            'healthcare' => ['Faster reporting cycles', 'Cleaner patient and operations data', 'Better executive visibility'],
            'energy-oil-gas' => ['Operational data consolidated', 'Field workflows simplified', 'Leadership reporting improved'],
            'government-public-sector' => ['Improved constituent service workflows', 'Modernized reporting', 'Lower manual follow-up'],
            'legal-social-services' => ['Reduced manual intake effort', 'Improved service coordination', 'Better outcome tracking'],
            'transportation-logistics' => ['Faster dispatch visibility', 'Reduced manual status updates', 'Improved delivery performance tracking'],
            'agriculture-cannabis' => ['Improved production visibility', 'Better compliance reporting', 'Simplified operations monitoring'],
        ][$industry] ?? ['Measurable productivity gains', 'Microsoft workloads deployed', 'Improved reporting confidence'];

        if (in_array('power-platform', $topics, true)) {
            $results[0] = 'Manual workflow effort reduced';
        }

        return $results;
    }

    private function caseStudyOutcomeTag(object $caseStudy): string
    {
        foreach (['outcome_tag', 'outcome_tags', 'results'] as $property) {
            if (!isset($caseStudy->{$property}) || $caseStudy->{$property} === null) {
                continue;
            }

            $value = $caseStudy->{$property};
            $values = is_array($value)
                ? $value
                : preg_split('/[\r\n,]+/', (string) $value);

            $values = array_values(array_filter(array_map(static fn ($item) => trim((string) $item), $values ?: [])));
            if (!empty($values)) {
                return $values[0];
            }
        }

        $fallback = $this->caseStudyResults($caseStudy);
        return trim((string) ($fallback[0] ?? ''));
    }

    private function caseStudyServices(object $caseStudy): array
    {
        $services = ['Microsoft solution architecture', 'Data and process modernization'];
        foreach ($this->inferTechnologyFilters($caseStudy) as $topic) {
            $services[] = $this->topicFilters()[$topic] ?? 'Microsoft platform delivery';
        }

        return array_values(array_unique($services));
    }

    private function caseStudyMetaDescription(object $caseStudy): string
    {
        $title = $this->caseStudyDisplayTitle($caseStudy);
        $technologyLabel = $this->topicFilters()[$this->inferTechnologyFilters($caseStudy)[0] ?? ''] ?? 'Microsoft Platform';
        $outcome = $this->caseStudyOutcomeTag($caseStudy) ?: 'measurable business outcomes';
        $summary = $this->makePreviewText((string) ($caseStudy->body ?? ''), 220);

        if ($summary !== '') {
            return Str::limit(
                $summary . ' Armely delivered this engagement using ' . $technologyLabel . ' to drive ' . Str::lower($outcome) . '.',
                160,
                ''
            );
        }

        return Str::limit(
            $title . ' challenge, solution, and quantified results. Armely used ' . $technologyLabel . ' to deliver ' . Str::lower($outcome) . '.',
            160,
            ''
        );
    }

    private function caseStudyHeroCopy(object $caseStudy): string
    {
        $title = $this->caseStudyDisplayTitle($caseStudy);
        $summary = $this->caseStudyLeadParagraph($caseStudy);

        if ($summary !== '') {
            return $title . ' preview: ' . $summary;
        }

        return 'Preview how ' . $title . ' addresses the challenge, solution approach, and measurable results before requesting the full PDF.';
    }

    private function caseStudyLeadParagraph(object $caseStudy): string
    {
        $body = html_entity_decode((string) ($caseStudy->body ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $paragraph = '';

        if (preg_match('/<p\b[^>]*>(.*?)<\/p>/is', $body, $matches)) {
            $paragraph = (string) ($matches[1] ?? '');
        } elseif (preg_match('/(?:\r?\n){2,}/', $body)) {
            $chunks = preg_split('/(?:\r?\n){2,}/', $body);
            $paragraph = (string) ($chunks[0] ?? '');
        } else {
            $paragraph = $body;
        }

        $cleaned = Str::of(strip_tags($paragraph))
            ->replace(["\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2015}", "\u{00AD}", "\u{FFFD}", 'Ã¢â‚¬â€˜', 'Ã¢â‚¬â€œ', 'Ã¢â‚¬â€'], '-')
            ->replace("\u{00A0}", ' ')
            ->replaceMatches('/\s+/u', ' ')
            ->trim();

        return (string) $cleaned;
    }

    private function whitePaperMetaDescription(object $paper): string
    {
        return Str::limit($this->makePreviewText((string) ($paper->body ?? $paper->preview ?? ''), 160) ?: 'Armely white papers on Microsoft Copilot, Power Platform governance, and data strategy for CXO and technology leaders in regulated industries.', 160, '');
    }

    private function staticResourceBySlug(string $slug): ?object
    {
        $resources = $this->whitePaperSampleCatalog() + [
            'microsoft-fabric-case-study-agricultural-operations' => [
                'title' => 'Microsoft Fabric Case Study for Agricultural Operations',
                'meta_description' => 'See how Microsoft Fabric can unify operational data, reporting, and analytics for agricultural operations with Armely implementation guidance.',
                'body' => 'A Microsoft Fabric case study preview for agricultural operations leaders. It outlines the challenge of fragmented operational data, the Fabric-based data and analytics solution, and the reporting outcomes leaders can use to improve decisions.',
                'topic' => 'fabric-data',
            ],
        ];

        if (!isset($resources[$slug])) {
            foreach ($resources as $resourceSlug => $resource) {
                if (Str::slug($resource['title']) === $slug) {
                    $slug = $resourceSlug;
                    break;
                }
            }
        }

        if (!isset($resources[$slug])) {
            return null;
        }

        return (object) array_merge([
            'id' => null,
            'images' => null,
            'pdf' => null,
            'slug' => $slug,
        ], $resources[$slug]);
    }

    private function caseStudyHasAttachment(object $caseStudy): bool
    {
        return $this->caseStudyPdfValue($caseStudy) !== '';
    }

    private function caseStudyPdfValue(object $caseStudy): string
    {
        foreach (['pdf_url', 'pdf'] as $column) {
            $value = trim((string) ($caseStudy->{$column} ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function caseStudyPreviewUrl(object $caseStudy): string
    {
        if (!$this->caseStudyHasAttachment($caseStudy) || empty($caseStudy->id)) {
            return '';
        }

        return URL::temporarySignedRoute(
            'case-studies.access',
            now()->addMinutes(30),
            ['caseStudy' => (int) $caseStudy->id, 'preview' => 1],
            false
        );
    }

    private function caseStudyOnePagerPreviewUrl(object $caseStudy): string
    {
        $preview = trim((string) ($caseStudy->listing_image ?? ''));
        if ($preview === '') {
            return '';
        }

        if (str_starts_with($preview, 'http://') || str_starts_with($preview, 'https://')) {
            return $preview;
        }

        $fileName = basename((string) parse_url($preview, PHP_URL_PATH) ?: $preview);
        if ($fileName === '') {
            return '';
        }

        // Prefer a dedicated one-pager asset, then fall back to the listing image.
        // Only return a URL when the file actually exists so the preview never 404s.
        foreach (['case-study-previews', 'images/case-study'] as $directory) {
            if (is_file(public_path($directory . '/' . $fileName))) {
                return asset($directory . '/' . rawurlencode($fileName));
            }
        }

        return '';
    }

    private function sanitizeOnePagerContentForDisplay(string $content): string
    {
        $allowedTags = '<h1><h2><h3><h4><p><br><hr><ul><ol><li><strong><b><em><i><blockquote><table><thead><tbody><tr><th><td>';
        $content = strip_tags($content, $allowedTags);
        $content = preg_replace_callback('/<([a-z][a-z0-9]*)(?:\s[^>]*)?>/i', static function (array $match): string {
            return '<' . strtolower($match[1]) . '>';
        }, $content) ?? '';

        return trim($content);
    }

    /**
     * Parse the lightweight structured one-pager format into the document design model.
     *
     * Supported labels (case-insensitive, at the start of a line):
     *   EYEBROW:    short kicker shown next to the ARMELY brand (optional)
     *   HEADLINE:   the large document title (required)
     *   INTRO:      lead paragraph under the headline (optional)
     *   CHALLENGE:  heading, followed by "- " bullet lines (left column)
     *   SOLUTION:   heading, followed by paragraph lines (right column)
     *   TABLE:      optional heading, followed by "before | after" rows
     *   CTA:        heading, followed by the call-to-action body lines
     *
     * Returns [] when the content is not in this format, so callers can fall
     * back to sanitized HTML/prose. No PDF text extraction is involved.
     */
    private function buildOnePagerDocument(string $content): array
    {
        $content = trim($content);
        if ($content === '') {
            return [];
        }

        // Normalize lightweight HTML (e.g. content saved from a rich editor) into
        // line-based text so the same labels parse whether pasted as text or HTML.
        if (str_contains($content, '<')) {
            $content = preg_replace_callback('/<table\b.*?<\/table>/is', static function (array $m): string {
                $rows = [];
                if (preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/is', $m[0], $trs)) {
                    foreach ($trs[1] as $tr) {
                        if (preg_match_all('/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/is', $tr, $cells)) {
                            $clean = array_map(static fn ($c) => trim(html_entity_decode(strip_tags((string) $c), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $cells[1]);
                            $rows[] = implode(' | ', array_slice($clean, 0, 2));
                        }
                    }
                }

                return "\nTABLE:\n" . implode("\n", $rows) . "\n";
            }, $content) ?? $content;
            $content = preg_replace('/<\s*li[^>]*>/i', "\n- ", $content) ?? $content;
            $content = preg_replace('/<\s*(\/p|\/div)\s*>/i', "\n\n", $content) ?? $content;
            $content = preg_replace('/<\s*(br\s*\/?|\/li|\/h[1-6]|\/tr)\s*>/i', "\n", $content) ?? $content;
            $content = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $content = trim($content);
        }

        if (!preg_match('/^\s*(HEADLINE|CHALLENGE|SOLUTION)\s*:/im', $content)) {
            return [];
        }

        $labels = ['eyebrow', 'headline', 'intro', 'challenge', 'solution', 'table', 'before/after', 'at a glance', 'cta'];
        $sections = [];
        $current = null;

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z\/ ]{2,20})\s*:\s*(.*)$/', $line, $m)
                && in_array($key = strtolower(trim($m[1])), $labels, true)) {
                $current = in_array($key, ['before/after', 'at a glance'], true) ? 'table' : $key;
                $sections[$current][] = trim($m[2]);
                continue;
            }

            if ($current !== null) {
                $sections[$current][] = $line;
            }
        }

        $firstLine = static fn (string $k): string => trim((string) ($sections[$k][0] ?? ''));
        $rest = static fn (string $k): array => array_slice($sections[$k] ?? [], 1);

        $headline = $firstLine('headline');
        if ($headline === '') {
            return [];
        }

        // Challenge bullets.
        $challenges = [];
        foreach ($rest('challenge') as $line) {
            $line = trim(preg_replace('/^[-•*]\s*/u', '', trim($line)) ?? '');
            if ($line !== '') {
                $challenges[] = $line;
            }
        }

        // Solution paragraphs (blank line separates paragraphs).
        $solution = [];
        $buffer = '';
        foreach ($rest('solution') as $line) {
            if (trim($line) === '') {
                if ($buffer !== '') {
                    $solution[] = $buffer;
                    $buffer = '';
                }
                continue;
            }
            $buffer = $buffer === '' ? trim($line) : $buffer . ' ' . trim($line);
        }
        if ($buffer !== '') {
            $solution[] = $buffer;
        }

        // Before/after comparison rows.
        $beforeHeading = 'Before';
        $afterHeading = 'After';
        $tableNeutral = false;
        $comparisons = [];
        foreach ($rest('table') as $line) {
            if (!str_contains($line, '|')) {
                continue;
            }
            // "# Left | Right" sets custom column headings (e.g. white-paper section lists),
            // rendered without the red/green before-after colouring.
            if (preg_match('/^\s*#\s*(.+?)\s*\|\s*(.+?)\s*$/', $line, $hm)) {
                $beforeHeading = $hm[1];
                $afterHeading = $hm[2];
                $tableNeutral = true;
                continue;
            }
            [$before, $after] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            if ($before === '' && $after === '') {
                continue;
            }
            if (strtolower($before) === 'before' && strtolower($after) === 'after') {
                $beforeHeading = $before;
                $afterHeading = $after;
                continue;
            }
            $comparisons[] = ['before' => $before, 'after' => $after];
        }

        $ctaBody = trim(implode(' ', array_map('trim', array_filter($rest('cta'), static fn ($l) => trim((string) $l) !== ''))));

        return array_filter([
            'eyebrow' => $firstLine('eyebrow'),
            'headline' => $headline,
            'intro' => trim(implode(' ', array_map('trim', array_filter([$firstLine('intro'), ...$rest('intro')], static fn ($l) => trim((string) $l) !== '')))),
            'challenge_heading' => $firstLine('challenge') ?: 'The challenge',
            'challenges' => $challenges,
            'solution_heading' => $firstLine('solution') ?: 'What Armely built',
            'solution' => $solution,
            'before_heading' => $beforeHeading,
            'after_heading' => $afterHeading,
            'table_neutral' => $tableNeutral,
            'table_heading' => $firstLine('table') ?: 'At a glance',
            'comparisons' => $comparisons,
            'cta_heading' => $firstLine('cta'),
            'cta_body' => $ctaBody,
        ], static fn ($value): bool => $value !== '' && $value !== []);
    }

    private function whitePaperHasAttachment(object $paper): bool
    {
        return $this->whitePaperPdfValue($paper) !== '';
    }

    private function whitePaperPdfValue(object $paper): string
    {
        foreach (['pdf', 'pdf_url'] as $column) {
            if (!Schema::hasColumn('white_paper', $column)) {
                continue;
            }

            $value = trim((string) ($paper->{$column} ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function whitePaperPreviewUrl(object $paper): string
    {
        if (!$this->whitePaperHasAttachment($paper) || empty($paper->id)) {
            return '';
        }

        return URL::temporarySignedRoute(
            'white-papers.access',
            now()->addMinutes(30),
            ['paper' => (int) $paper->id, 'preview' => 1],
            false
        );
    }

    private function whitePaperCaseStudyViewModel(object $paper): object
    {
        $viewModel = new \stdClass();
        $title = trim((string) ($paper->title ?? 'White Paper'));
        $category = trim((string) ($paper->category ?? 'White Paper'));
        $previewSource = trim((string) ($paper->body ?? $paper->preview ?? ''));
        $previewText = $this->makePreviewText($previewSource !== '' ? $previewSource : $title, 320);
        $paragraphs = $this->splitWhitePaperPreviewParagraphs($previewSource !== '' ? $previewSource : $previewText);

        // Build the same structured one-pager document used by case studies so
        // white papers render in the identical authored-document preview format.
        // Authored one-pager content wins; otherwise the body acts as the source.
        $rawOnePager = trim((string) ($paper->one_pager_content ?? ''));
        if ($rawOnePager === '') {
            $rawOnePager = $previewSource;
        }

        $onePagerDocument = $this->buildOnePagerDocument($rawOnePager);
        $onePagerContent = '';
        if (empty($onePagerDocument)) {
            $onePagerContent = $this->sanitizeOnePagerContentForDisplay($rawOnePager);
            // Wrap plain prose (no block tags) into paragraphs so it matches the
            // document styling instead of rendering as one unspaced run of text.
            if ($onePagerContent !== '' && !str_contains($onePagerContent, '<')) {
                $blocks = array_values(array_filter(array_map('trim', preg_split('/\r?\n{2,}/', $onePagerContent) ?: [])));
                $onePagerContent = implode('', array_map(static fn ($block) => '<p>' . e($block) . '</p>', $blocks));
            }
        }

        $viewModel->id = $paper->id ?? null;
        $viewModel->slug = $paper->slug ?? $this->resourceSlug($paper);
        $viewModel->title = $title;
        $viewModel->display_title = $title;
        $viewModel->category = $category !== '' ? $category : 'White Paper';
        $viewModel->technology_label = $this->topicFilters()[(string) ($paper->topic ?? '')] ?? 'Microsoft Platform';
        $viewModel->listing_image = '';
        $viewModel->preview = $previewText;
        $viewModel->body = $previewSource;
        $viewModel->preview_source_url = $this->whitePaperPreviewUrl($paper);
        $viewModel->one_pager_document = $onePagerDocument;
        $viewModel->one_pager_content = $onePagerContent;
        $viewModel->pdf_preview_url = '';
        $viewModel->pdf_preview_text = !empty($onePagerDocument)
            ? (string) ($onePagerDocument['intro'] ?? $onePagerDocument['headline'] ?? $previewText)
            : $previewText;
        $viewModel->pdf_preview_source = $previewText !== '' ? 'PDF text' : 'PDF unavailable';
        $viewModel->pdf_preview_sections = $previewText !== ''
            ? [[
                'heading' => 'Overview',
                'paragraphs' => $paragraphs,
            ]]
            : [];
        $viewModel->pdf_preview_paragraphs = $paragraphs;
        $viewModel->outcome_tag = 'Full PDF access';
        $viewModel->results = [
            'Request secure access',
            'Review the previewed first page',
            'Download the full white paper',
        ];
        $viewModel->services = ['White Paper'];
        $viewModel->hero_copy = $previewText;

        return $viewModel;
    }

    private function splitWhitePaperPreviewParagraphs(string $text): array
    {
        $cleaned = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($cleaned === '') {
            return [];
        }

        $parts = preg_split('/(?<=[.!?])\s+/', $cleaned) ?: [];
        $parts = array_values(array_filter(array_map(static function ($part) {
            return trim((string) $part);
        }, $parts)));

        return array_slice($parts, 0, 5);
    }

    private function industryFilters(): array
    {
        return Cache::remember('case_studies_industry_filters_v3', now()->addMinutes(15), function (): array {
            if (Schema::hasTable('case_study_categories')) {
                try {
                    $managed = DB::table('case_study_categories')
                        ->select('slug', 'name')
                        ->where('is_active', true)
                        ->orderBy('sort_order')
                        ->orderBy('name')
                        ->get();

                    if ($managed->isNotEmpty()) {
                        $filters = $this->defaultIndustryFilters();
                        foreach ($managed as $category) {
                            $rawKey = trim((string) ($category->slug ?? ''));
                            $label = trim((string) ($category->name ?? ''));
                            if ($rawKey === '' || $label === '') {
                                continue;
                            }

                            $key = $this->normalizedIndustryKey($rawKey)
                                ?? $this->normalizedIndustryKey($label)
                                ?? Str::slug(Str::lower($rawKey));
                            $filters[$key] = $label;
                        }

                        return $filters;
                    }
                } catch (QueryException $e) {
                    Log::warning('Failed to load managed case-study categories', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $this->defaultIndustryFilters();
        });
    }

    /**
     * Item counts per filter option, computed with the same queries the listing uses
     * so a non-zero count always means clicking the option shows results.
     *
     * @return array{case_topics: array<string,int>, case_industries: array<string,int>, white_topics: array<string,int>}
     */
    private function filterOptionCounts(): array
    {
        return Cache::remember('case_studies_filter_counts_v1', now()->addMinutes(10), function (): array {
            $counts = ['case_topics' => [], 'case_industries' => [], 'white_topics' => []];

            try {
                foreach (array_keys($this->topicFilters()) as $key) {
                    $counts['case_topics'][$key] = $this->allCaseStudies(Request::create('/case-studies', 'GET', ['case_topic' => $key]))->count();
                    $counts['white_topics'][$key] = $this->allWhitePapers(Request::create('/case-studies', 'GET', ['white_topic' => $key]))->count();
                }
                foreach (array_keys($this->industryFilters()) as $key) {
                    $counts['case_industries'][$key] = $this->allCaseStudies(Request::create('/case-studies', 'GET', ['industry' => $key]))->count();
                }
            } catch (\Throwable $e) {
                Log::warning('Case study filter counts failed; showing all filters', ['error' => $e->getMessage()]);
                // Fall back to "everything has results" so filters never disappear on an error.
                $counts['case_topics'] = array_fill_keys(array_keys($this->topicFilters()), 1);
                $counts['white_topics'] = $counts['case_topics'];
                $counts['case_industries'] = array_fill_keys(array_keys($this->industryFilters()), 1);
            }

            return $counts;
        });
    }

    private function defaultIndustryFilters(): array
    {
        return [
            'healthcare' => 'Healthcare',
            'energy-oil-gas' => 'Energy (Oil & Gas)',
            'government-public-sector' => 'Government & Public Sector',
            'legal-social-services' => 'Legal (Social Services)',
            'transportation-logistics' => 'Transportation & Logistics',
            'agriculture-cannabis' => 'Agriculture/Cannabis',
            'higher-education' => 'Higher Education',
            'financial-services' => 'Financial Services',
        ];
    }

    private function normalizedIndustryKey(string $value): ?string
    {
        // "Agriculture/Cannabis" must slug to "agriculture-cannabis", not "agriculturecannabis",
        // otherwise a managed category duplicates the built-in one in the filter list.
        $slug = Str::slug(Str::lower(trim(str_replace(['/', '\\', '|'], ' ', $value))));
        if ($slug === '') {
            return null;
        }

        $aliases = [
            'healthcare' => 'healthcare',
            'health-care' => 'healthcare',
            'energy' => 'energy-oil-gas',
            'energy-utilities' => 'energy-oil-gas',
            'oil-gas' => 'energy-oil-gas',
            'oil-and-gas' => 'energy-oil-gas',
            'government-public-sector' => 'government-public-sector',
            'government' => 'government-public-sector',
            'public-sector' => 'government-public-sector',
            'state-local-government' => 'government-public-sector',
            'local-government' => 'government-public-sector',
            'legal' => 'legal-social-services',
            'social-services' => 'legal-social-services',
            'legal-social-services' => 'legal-social-services',
            'transportation' => 'transportation-logistics',
            'transportation-logistics' => 'transportation-logistics',
            'logistics' => 'transportation-logistics',
            'agriculture' => 'agriculture-cannabis',
            'agriculture-cannabis' => 'agriculture-cannabis',
            'cannabis' => 'agriculture-cannabis',
            'education' => 'higher-education',
            'higher-education' => 'higher-education',
            'university' => 'higher-education',
            'finance' => 'financial-services',
            'financial-services' => 'financial-services',
            'banking' => 'financial-services',
            'high-tech' => null,
            'high-tech-consulting' => null,
            'power-platform' => null,
        ];

        if (array_key_exists($slug, $aliases)) {
            return $aliases[$slug];
        }

        return array_key_exists($slug, $this->defaultIndustryFilters()) ? $slug : null;
    }

    private function topicFilters(): array
    {
        return Cache::remember('case_studies_topic_filters', now()->addMinutes(15), function (): array {
            if (Schema::hasTable('case_study_technologies')) {
                try {
                    $managed = DB::table('case_study_technologies')
                        ->select('slug', 'name')
                        ->where('is_active', true)
                        ->orderBy('sort_order')
                        ->orderBy('name')
                        ->get();

                    if ($managed->isNotEmpty()) {
                        $filters = [];
                        foreach ($managed as $technology) {
                            $key = trim((string) ($technology->slug ?? ''));
                            $label = trim((string) ($technology->name ?? ''));
                            if ($key === '' || $label === '') {
                                continue;
                            }

                            $filters[$key] = $label;
                        }

                        if (!empty($filters)) {
                            return $filters;
                        }
                    }
                } catch (QueryException $e) {
                    Log::warning('Failed to load managed case-study technologies', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $this->defaultTopicFilters();
        });
    }

    private function defaultTopicFilters(): array
    {
        $filters = [];
        foreach (\App\Models\CaseStudyTechnology::defaults() as $name => $slug) {
            $filters[$slug] = $name;
        }

        return $filters;
    }

    private function portfolioStats(): array
    {
        return [
            ['value' => '6+', 'label' => 'Industries served'],
            ['value' => '4', 'label' => 'Microsoft workload families'],
            ['value' => '8+', 'label' => 'Client transformation stories'],
            ['value' => '72%', 'label' => 'Customer retention signal'],
        ];
    }

    private function relatedCaseStudies(object $caseStudy): \Illuminate\Support\Collection
    {
        if (!$this->isTableQueryable('industry_listings')) {
            return collect();
        }

        try {
            return DB::table('industry_listings')
                ->select($this->caseStudySelectColumns())
                ->where('id', '!=', (int) ($caseStudy->id ?? 0))
                ->orderByDesc('id')
                ->limit(3)
                ->get()
                ->map(function ($item) {
                    $item->slug = $this->caseStudySlug($item);
                    $item->preview = $this->makePreviewText((string) ($item->body ?? ''), 90);
                    return $item;
                });
        } catch (QueryException $e) {
            return collect();
        }
    }

    private function caseStudySelectColumns(): array
    {
        $columns = ['id', 'category', 'listing_image', 'body', 'pdf_url'];
        if ($this->safeHasColumn('industry_listings', 'pdf')) {
            $columns[] = 'pdf';
        }
        if ($this->safeHasColumn('industry_listings', 'technology')) {
            $columns[] = 'technology';
        }
        if ($this->safeHasColumn('industry_listings', 'outcome_tag')) {
            $columns[] = 'outcome_tag';
        }
        if ($this->safeHasColumn('industry_listings', 'title')) {
            $columns[] = 'title';
        }
        if ($this->safeHasColumn('industry_listings', 'one_pager_content')) {
            $columns[] = 'one_pager_content';
        }

        return $columns;
    }

    private function whitePaperSelectColumns(): array
    {
        $columns = ['id'];
        foreach (['title', 'body', 'images', 'pdf', 'slug', 'meta_description', 'topic', 'category', 'industry', 'one_pager_content'] as $column) {
            if ($this->safeHasColumn('white_paper', $column)) {
                $columns[] = $column;
            }
        }

        return $columns;
    }

    private function whitePaperTopicTerms(string $topic): array
    {
        return match ($topic) {
            'fabric-data' => ['fabric', 'power bi', 'data', 'analytics', 'warehouse', 'lakehouse'],
            'power-platform' => ['power platform', 'power apps', 'power automate', 'power pages'],
            'ai-cognitive-services' => ['ai', 'copilot', 'cognitive', 'agent'],
            'sharepoint-collaboration' => ['sharepoint', 'teams', 'collaboration', 'intranet'],
            default => [Str::lower((string) ($this->topicFilters()[$topic] ?? $topic))],
        };
    }

    private function whitePaperSampleCatalog(): array
    {
        return [
            'microsoft-copilot-commercial-enterprise' => [
                'title' => 'Microsoft Copilot Commercial Enterprise Guide',
                'meta_description' => 'Armely guidance for commercial enterprises planning Microsoft Copilot adoption, governance, readiness, security, and measurable AI productivity outcomes.',
                'body' => 'A practical guide for commercial enterprise leaders planning Microsoft Copilot adoption. Preview the readiness questions, governance decisions, security model, and rollout patterns that help organizations move from experimentation to measurable productivity.',
                'topic' => 'ai-cognitive-services',
            ],
            'microsoft-copilot-public-sector' => [
                'title' => 'Microsoft Copilot Public Sector Guide',
                'meta_description' => 'Armely public sector guidance for Microsoft Copilot readiness, governance, compliance, and responsible AI adoption across agencies.',
                'body' => 'A public sector planning guide for agency CIOs and technology leaders. The preview covers governance, data protection, responsible AI controls, and adoption planning for Microsoft Copilot in regulated environments.',
                // Preview generated from Armely's public-sector Copilot white paper PDF.
                'one_pager_content' => 'EYEBROW: White Paper | Public Sector
HEADLINE: Microsoft Copilot for Public Sector
INTRO: An Executive Decision Guide for Agency and Institutional Leaders
CHALLENGE: What Public Sector CXOs Need to Know Before They Approve
- The ATO process for federal agencies adds 60 to 120 days to a deployment timeline that commercial organizations do not experience. Plan for this before committing to a go-live date.
- GCC and GCC High environments carry feature limitations relative to commercial Copilot. Validate feature availability in the specific government cloud environment before scoping the deployment.
- Privacy Act obligations, FOIA implications, and federal records law each create governance requirements that are unique to government. None of them can be addressed after the fact.
- Government employees respond to mission-outcome framing, not productivity marketing. The communication and training strategy must reflect this or adoption will stall.
- Section 508 accessibility compliance is a legal requirement for federal agencies. All training materials and any Copilot-adjacent tools must meet this standard before delivery.
- Procurement must run through an approved contract vehicle. Confirm the vehicle before engaging an implementation partner or signing a statement of work.
SOLUTION: Executive Summary
Microsoft Copilot is one of the most consequential technology decisions a public sector leader will face in the next two years. The mission case is real: government knowledge workers who adopt Copilot effectively recapture one to two hours per day, meeting overhead drops, and institutional knowledge becomes accessible in seconds instead of requiring a senior colleague\'s time. Agencies that compress administrative cycle times redirect that capacity toward mission delivery. That is the case for investing.

The risk in public sector is different in kind from commercial risk. Government AI deployments carry authorization obligations, statutory privacy requirements, records management law, procurement constraints, and workforce relations dynamics that do not exist in the private sector. A public sector leader who treats a Copilot deployment as a standard software rollout will encounter compliance gaps, authorization delays, and workforce objections that were entirely preventable with proper preparation.

This paper is written for agency CIOs, state technology executives, university chief information officers, and the senior leaders who report to them. It does not recite product specifications. It covers the compliance landscape, the authorization sequencing, the governance requirements, and the human realities specific to government and institutional environments. Every section drives toward a decision a public sector executive actually has to make.
TABLE: Inside this white paper
# Section | What it covers
Section 1 | What Copilot Does in a Government Context
Section 2 | The Compliance Landscape
Section 3 | Cloud Environment and Procurement
Section 4 | Authorization and Pre-Deployment Readiness
Section 5 | Governance Framework
Section 6 | Deployment Framework
Section 7 | Training That Works in Government
Section 8 | Risk Management
Section 9 | ROI and Mission Impact Measurement
CTA: Engage Armely
To discuss your commercial Copilot deployment, contact Armely at advisory@armely.com or visit www.armely.com to schedule an executive briefing. Our team is available for readiness assessments, full-program implementation, and advisory engagements scoped to where your organization is in the process.',
                'topic' => 'ai-cognitive-services',
            ],
            'microsoft-copilot-commercial-cxo-guide' => [
                'title' => 'Microsoft Copilot Commercial CXO Guide',
                'meta_description' => 'A condensed Armely CXO guide to Microsoft Copilot strategy, business value, governance, and executive adoption planning.',
                'body' => 'A concise executive guide for commercial leaders evaluating Microsoft Copilot. It frames business value, readiness, governance, and rollout priorities in CXO language before the full gated download.',
                'topic' => 'ai-cognitive-services',
            ],
            'microsoft-copilot-government-cxo-guide' => [
                'title' => 'Microsoft Copilot Government CXO Guide',
                'meta_description' => 'A condensed Armely CXO guide for government Microsoft Copilot strategy, compliance, governance, and responsible adoption.',
                'body' => 'A concise executive guide for government and public sector leaders evaluating Microsoft Copilot. It summarizes the governance, compliance, security, and adoption decisions that should be clear before deployment.',
                'topic' => 'ai-cognitive-services',
            ],
            'power-platform-governance-playbook' => [
                'title' => 'Power Platform Governance Playbook',
                'meta_description' => 'A practical guide to Power Platform governance, environment strategy, and maker enablement for enterprise teams.',
                'body' => 'A practical governance playbook for teams standardizing Power Apps, Power Automate, and Power Pages. The preview focuses on environment strategy, makers, approvals, and how to scale responsibly without blocking delivery.',
                'topic' => 'power-platform',
            ],
            'fabric-analytics-readiness-guide' => [
                'title' => 'Microsoft Fabric Analytics Readiness Guide',
                'meta_description' => 'See how organizations can prepare for Microsoft Fabric adoption with a practical readiness and governance approach.',
                'body' => 'A readiness guide for data leaders evaluating Microsoft Fabric. It outlines where Fabric fits, what to plan before implementation, and how to connect data, governance, and reporting without creating another silo.',
                'topic' => 'fabric-data',
            ],
        ];
    }

    private function whitePaperSampleCollection(): \Illuminate\Support\Collection
    {
        return collect($this->whitePaperSampleCatalog())->map(function (array $paper, string $slug) {
            return (object) array_merge([
                'id' => null,
                'images' => null,
                'pdf' => null,
                'slug' => $slug,
                'category' => 'White Paper',
                'industry' => '',
                'topic' => '',
            ], $paper, [
                'slug' => $slug,
                'preview' => $this->makePreviewText((string) ($paper['body'] ?? ''), 120),
            ]);
        })->values();
    }

    private function whitePaperSamplePaginator(Request $request): LengthAwarePaginator
    {
        $topic = (string) $request->query('white_topic', '');
        $hasActiveFilter = false;
        $items = $this->whitePaperSampleCollection();

        if ($topic !== '' && array_key_exists($topic, $this->topicFilters())) {
            $hasActiveFilter = true;
            $terms = $this->whitePaperTopicTerms($topic);
            $items = $items->filter(function (object $paper) use ($terms) {
                $haystack = Str::lower(trim(implode(' ', array_filter([
                    (string) ($paper->title ?? ''),
                    (string) ($paper->body ?? ''),
                    (string) ($paper->meta_description ?? ''),
                    (string) ($paper->slug ?? ''),
                    (string) ($paper->topic ?? ''),
                    (string) ($paper->category ?? ''),
                    (string) ($paper->industry ?? ''),
                ]))));

                foreach ($terms as $term) {
                    if ($term !== '' && str_contains($haystack, Str::lower((string) $term))) {
                        return true;
                    }
                }

                return false;
            })->values();
        }

        $perPage = $hasActiveFilter ? max($items->count(), 1) : 6;
        $currentPage = max((int) $request->query('paper_page', 1), 1);
        $pagedItems = $items->slice(($currentPage - 1) * $perPage, $perPage)->values();

        return new LengthAwarePaginator(
            $pagedItems,
            $items->count(),
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'query' => $request->query(),
                'pageName' => 'paper_page',
            ]
        );
    }

    private function whitePaperSampleCollectionForRequest(Request $request): Collection
    {
        $topic = (string) $request->query('white_topic', '');
        $items = $this->whitePaperSampleCollection();

        if ($topic !== '' && array_key_exists($topic, $this->topicFilters())) {
            $terms = $this->whitePaperTopicTerms($topic);
            $items = $items->filter(function (object $paper) use ($terms) {
                $haystack = Str::lower(trim(implode(' ', array_filter([
                    (string) ($paper->title ?? ''),
                    (string) ($paper->body ?? ''),
                    (string) ($paper->meta_description ?? ''),
                    (string) ($paper->slug ?? ''),
                    (string) ($paper->topic ?? ''),
                    (string) ($paper->category ?? ''),
                    (string) ($paper->industry ?? ''),
                ]))));

                foreach ($terms as $term) {
                    if ($term !== '' && str_contains($haystack, Str::lower((string) $term))) {
                        return true;
                    }
                }

                return false;
            })->values();
        }

        return $items;
    }

    private function makePreviewText(string $value, int $limit): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $cleaned = Str::of(strip_tags($decoded))
            ->replace(["\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2015}", "\u{00AD}", "\u{FFFD}", 'â€‘', 'â€“', 'â€”'], '-')
            ->replace("\u{00A0}", ' ')
            ->replaceMatches('/\s+/u', ' ')
            ->trim();

        return Str::limit((string) $cleaned, $limit);
    }

    private function verifyRecaptcha(string $token): bool
    {
        if (config('services.recaptcha.bypass', false)) {
            return true;
        }

        $secret = config('services.recaptcha.secret_key', env('CAPTURE_SECRET_KEY'));
        if (!$secret) {
            Log::warning('Case studies lead: missing reCAPTCHA secret key');
            return false;
        }

        try {
            $response = Http::asForm()->timeout(10)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => request()->ip(),
            ]);

            return (bool) data_get($response->json(), 'success', false);
        } catch (\Throwable $e) {
            Log::error('Case studies lead reCAPTCHA exception', ['error' => $e->getMessage()]);
            return false;
        }
    }

    private function emailValidationRule(): string
    {
        // Keep request validation fast; DNS checks are handled in deliverability logic.
        $checks = ['rfc', 'filter'];

        // Egulias spoof validation depends on the PHP Intl extension.
        if (extension_loaded('intl')) {
            $checks[] = 'spoof';
        }

        return 'email:' . implode(',', $checks);
    }

    private function leadErrorResponse(Request $request, array $errors)
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'ok' => false,
                'message' => 'Please correct the highlighted fields and try again.',
                'errors' => $errors,
            ], 422);
        }

        return back()->withErrors($errors)->withInput();
    }

    private function sendCaseStudyLeadEmail(array $payload): bool
    {
        try {
            $fromEmail = trim((string) AzureMailService::outboundFromEmail());
            if ($fromEmail === '') {
                $fromEmail = trim((string) config('mail.from.address', ''));
            }

            if ($fromEmail === '') {
                Log::warning('Case studies lead email skipped: missing sender address');
                return false;
            }

            $adminRecipients = app(\App\Services\NewsletterNotificationService::class)->adminRecipientEmails();

            $mailer = new AzureMailService();
            $subject = 'Case Studies Lead: ' . $payload['interest'];

            $userHtml = view('emails.case-studies.resource-download', [
                'name' => $payload['name'],
                'resourceTitle' => $payload['resource_title'],
                'resourceTypeLabel' => $payload['resource_type_label'],
                'downloadUrl' => $payload['download_url'],
                'expiresAt' => $payload['expires_at'],
            ])->render();

            // Prioritize customer delivery first, then send admin notifications best-effort.
            $userSent = $this->sendEmailWithFallback(
                $mailer,
                $fromEmail,
                (string) $payload['email'],
                'Your secure Armely download link',
                $userHtml,
                true,
                false
            );

            $html = view('emails.case-studies.admin-lead-notification', [
                'name' => (string) ($payload['name'] ?? ''),
                'email' => (string) ($payload['email'] ?? ''),
                'phone' => (string) ($payload['phone'] ?? ''),
                'organization' => (string) ($payload['organization'] ?? ''),
                'jobTitle' => (string) ($payload['job_title'] ?? ''),
                'country' => (string) ($payload['country'] ?? ''),
                'interest' => (string) ($payload['interest'] ?? ''),
                'requestedResource' => (string) ($payload['requested_resource'] ?? ''),
                'caseStudyId' => (string) ($payload['case_study_id'] ?? ''),
                'whitePaperId' => (string) ($payload['white_paper_id'] ?? ''),
                'expiresAt' => (string) ($payload['expires_at'] ?? ''),
                'message' => (string) ($payload['message'] ?? ''),
            ])->render();

            foreach ($adminRecipients as $adminRecipient) {
                $this->sendEmailWithFallback($mailer, $fromEmail, $adminRecipient, $subject, $html);
            }

            return $userSent;
        } catch (\Throwable $e) {
            Log::warning('Case studies lead email failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    private function sendEmailWithFallback(
        AzureMailService $mailer,
        string $fromEmail,
        string $toEmail,
        string $subject,
        string $html,
        bool $saveToSent = true,
        bool $validateRecipient = true
    ): bool {
        $azureSent = $mailer->sendEmail($fromEmail, $toEmail, $subject, $html, $saveToSent, $validateRecipient);
        if ($azureSent) {
            return true;
        }

        // Retry Graph once before falling back to SMTP/log driver.
        $azureRetrySent = (new AzureMailService())->sendEmail($fromEmail, $toEmail, $subject, $html, $saveToSent, $validateRecipient);
        if ($azureRetrySent) {
            Log::warning('Case studies email sent via Graph retry', [
                'to' => $toEmail,
                'subject' => $subject,
            ]);

            return true;
        }

        try {
            $resolvedFrom = trim($fromEmail) !== '' ? trim($fromEmail) : (string) config('mail.from.address', '');

            if (trim((string) $resolvedFrom) === '') {
                Log::warning('Case studies email fallback skipped: missing from address', [
                    'to' => $toEmail,
                    'subject' => $subject,
                ]);

                return false;
            }

            Mail::html($html, function ($message) use ($resolvedFrom, $toEmail, $subject) {
                $message->from($resolvedFrom, (string) config('mail.from.name', config('app.name', 'Armely')))
                    ->to($toEmail)
                    ->subject($subject);

                $replyTo = AzureMailService::replyToEmail();
                if ($replyTo !== null && $replyTo !== '') {
                    $message->replyTo($replyTo);
                }
            });

            Log::warning('Case studies email sent via fallback mailer', [
                'to' => $toEmail,
                'subject' => $subject,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Case studies email fallback failed', [
                'to' => $toEmail,
                'subject' => $subject,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function buildDownloadDetails(array $data, string $email): ?array
    {
        $expiresAt = now()->addHours(24);
        $caseStudyId = (int) ($data['case_study_id'] ?? 0);
        if ($caseStudyId > 0 && $this->isTableQueryable('industry_listings')) {
            $selectColumns = ['id', 'category', 'pdf_url'];
            if ($this->safeHasColumn('industry_listings', 'pdf')) {
                $selectColumns[] = 'pdf';
            }

            $query = DB::table('industry_listings')
                ->select($selectColumns)
                ->where('id', $caseStudyId);

            if (Schema::hasColumn('industry_listings', 'title')) {
                $query->addSelect('title');
            }

            $record = $query->first();

            if ($record && $this->caseStudyPdfValue($record) !== '') {
                $resourceTitle = trim((string) ($record->title ?? ''));
                if ($resourceTitle === '') {
                    $resourceTitle = (string) ($record->category ?? ('Case Study #' . $caseStudyId));
                }

                return [
                    'resource_title' => $resourceTitle,
                    'resource_type_label' => 'Case Study',
                    'download_url' => url(URL::temporarySignedRoute('case-studies.access', $expiresAt, ['caseStudy' => $caseStudyId, 'em' => sha1($email)], false)),
                    'expires_at' => $expiresAt->format('M d, Y h:i A T'),
                ];
            }
        }

        $whitePaperId = (int) ($data['white_paper_id'] ?? 0);
        if ($whitePaperId > 0 && $this->isTableQueryable('white_paper')) {
            $query = DB::table('white_paper')
                ->select('id', 'title')
                ->where('id', $whitePaperId);

            if (Schema::hasColumn('white_paper', 'pdf')) {
                $query->addSelect('pdf');
            }
            if (Schema::hasColumn('white_paper', 'pdf_url')) {
                $query->addSelect('pdf_url');
            }

            $record = $query->first();

            if ($record && $this->whitePaperHasAttachment($record)) {
                return [
                    'resource_title' => (string) ($record->title ?? ('White Paper #' . $whitePaperId)),
                    'resource_type_label' => 'White Paper',
                    'download_url' => url(URL::temporarySignedRoute('white-papers.access', $expiresAt, ['paper' => $whitePaperId, 'em' => sha1($email)], false)),
                    'expires_at' => $expiresAt->format('M d, Y h:i A T'),
                ];
            }
        }

        $requestedResource = trim((string) ($data['requested_resource'] ?? ''));
        if ($requestedResource !== '') {
            $slug = Str::slug($requestedResource);
            if ($slug !== '') {
                $caseStudy = $this->findCaseStudyBySlug($slug);
                if ($caseStudy && $this->caseStudyHasAttachment($caseStudy)) {
                    return [
                        'resource_title' => $this->caseStudyDisplayTitle($caseStudy),
                        'resource_type_label' => 'Case Study',
                        'download_url' => url(URL::temporarySignedRoute('case-studies.access', $expiresAt, ['caseStudy' => (int) $caseStudy->id, 'em' => sha1($email)], false)),
                        'expires_at' => $expiresAt->format('M d, Y h:i A T'),
                    ];
                }

                $whitePaper = $this->findWhitePaperBySlug($slug);
                if ($whitePaper && $this->whitePaperHasAttachment($whitePaper)) {
                    return [
                        'resource_title' => (string) ($whitePaper->title ?? 'White Paper'),
                        'resource_type_label' => 'White Paper',
                        'download_url' => url(URL::temporarySignedRoute('white-papers.access', $expiresAt, ['paper' => (int) $whitePaper->id, 'em' => sha1($email)], false)),
                        'expires_at' => $expiresAt->format('M d, Y h:i A T'),
                    ];
                }
            }

            $staticResource = $this->staticResourceBySlug($slug);
            if ($staticResource && $this->isTableQueryable('white_paper')) {
                $resolvedPaper = $this->findWhitePaperBySlug((string) ($staticResource->slug ?? $slug));
                if ($resolvedPaper && $this->whitePaperHasAttachment($resolvedPaper)) {
                    return [
                        'resource_title' => (string) ($resolvedPaper->title ?? $staticResource->title),
                        'resource_type_label' => 'White Paper',
                        'download_url' => url(URL::temporarySignedRoute('white-papers.access', $expiresAt, ['paper' => (int) $resolvedPaper->id, 'em' => sha1($email)], false)),
                        'expires_at' => $expiresAt->format('M d, Y h:i A T'),
                    ];
                }
            }
        }

        return null;
    }

    private function downloadRemotePdf(string $url, string $fallbackName, bool $inlinePreview = false)
    {
        try {
            $response = Http::timeout(20)->get($url);
            if (!$response->successful() || !str_starts_with(ltrim($response->body()), '%PDF-')) {
                Log::warning('Failed to proxy remote PDF download: unsuccessful response or non-PDF body', [
                    'url' => $url,
                    'status' => $response->status(),
                ]);

                return redirect()->route('case-studies.index')
                    ->withErrors(['access' => 'This file could not be retrieved right now. Please request a fresh secure link and try again.']);
            }

            $filename = basename(parse_url($url, PHP_URL_PATH) ?: $fallbackName);
            if ($filename === '' || $filename === '/') {
                $filename = $fallbackName;
            }

            return response($response->body(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => ($inlinePreview ? 'inline' : 'attachment') . '; filename="' . $filename . '"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to proxy remote PDF download', ['url' => $url, 'error' => $e->getMessage()]);

            return redirect()->route('case-studies.index')
                ->withErrors(['access' => 'This file could not be retrieved right now. Please request a fresh secure link and try again.']);
        }
    }

    private function isDeliverableEmail(string $email): bool
    {
        return AzureMailService::isDeliverableEmail($email);
    }

    private function normalizeAmpEncodedSignatureQuery(Request $request): ?string
    {
        // Some request parsers decode entities in the query bag but retain them in QUERY_STRING.
        $query = [];
        parse_str((string) $request->server->get('QUERY_STRING', ''), $query);
        $normalized = [];
        $changed = false;

        foreach ($query as $key => $value) {
            $targetKey = (string) $key;
            while (str_starts_with($targetKey, 'amp;')) {
                $targetKey = substr($targetKey, 4);
                $changed = true;
            }

            if ($targetKey === '') {
                $changed = true;
                continue;
            }

            if (!array_key_exists($targetKey, $normalized)) {
                $normalized[$targetKey] = $value;
            }
        }

        if (!$changed) {
            return null;
        }

        return $request->url() . '?' . http_build_query($normalized, '', '&', PHP_QUERY_RFC3986);
    }

    private function grantCaseStudyAccess(Request $request, string $email, int $caseStudyId): void
    {
        $normalizedEmail = strtolower(trim($email));
        $sessionIds = array_values(array_unique(array_map('intval', (array) $request->session()->get('case_studies_access_ids', []))));
        if (!in_array($caseStudyId, $sessionIds, true)) {
            $sessionIds[] = $caseStudyId;
        }

        $request->session()->put('case_studies_access_ids', $sessionIds);
        $request->session()->put('case_studies_access_email', $normalizedEmail);

        $cacheKey = $this->caseStudyAccessCacheKey($normalizedEmail);
        $cachedIds = array_values(array_unique(array_map('intval', (array) Cache::get($cacheKey, []))));
        if (!in_array($caseStudyId, $cachedIds, true)) {
            $cachedIds[] = $caseStudyId;
        }

        Cache::put($cacheKey, $cachedIds, now()->addDays(30));
    }

    private function hasCaseStudyAccess(Request $request, int $caseStudyId): bool
    {
        $sessionIds = array_map('intval', (array) $request->session()->get('case_studies_access_ids', []));
        if (in_array($caseStudyId, $sessionIds, true)) {
            return true;
        }

        $email = strtolower(trim((string) $request->session()->get('case_studies_access_email', '')));
        if ($email === '') {
            return false;
        }

        $cachedIds = array_map('intval', (array) Cache::get($this->caseStudyAccessCacheKey($email), []));
        if (in_array($caseStudyId, $cachedIds, true)) {
            $request->session()->put('case_studies_access_ids', array_values(array_unique(array_merge($sessionIds, $cachedIds))));
            return true;
        }

        return false;
    }

    private function getGrantedCaseStudyIds(Request $request): array
    {
        $sessionIds = array_map('intval', (array) $request->session()->get('case_studies_access_ids', []));
        $email = strtolower(trim((string) $request->session()->get('case_studies_access_email', '')));

        if ($email === '') {
            return array_values(array_unique($sessionIds));
        }

        $cachedIds = array_map('intval', (array) Cache::get($this->caseStudyAccessCacheKey($email), []));
        return array_values(array_unique(array_merge($sessionIds, $cachedIds)));
    }

    private function caseStudyAccessCacheKey(string $email): string
    {
        return 'case_study_access:' . sha1(strtolower(trim($email)));
    }

    private function grantWhitePaperAccess(Request $request, string $email, int $whitePaperId): void
    {
        $normalizedEmail = strtolower(trim($email));
        $sessionIds = array_values(array_unique(array_map('intval', (array) $request->session()->get('white_papers_access_ids', []))));
        if (!in_array($whitePaperId, $sessionIds, true)) {
            $sessionIds[] = $whitePaperId;
        }

        $request->session()->put('white_papers_access_ids', $sessionIds);
        $request->session()->put('case_studies_access_email', $normalizedEmail);

        $cacheKey = $this->whitePaperAccessCacheKey($normalizedEmail);
        $cachedIds = array_values(array_unique(array_map('intval', (array) Cache::get($cacheKey, []))));
        if (!in_array($whitePaperId, $cachedIds, true)) {
            $cachedIds[] = $whitePaperId;
        }

        Cache::put($cacheKey, $cachedIds, now()->addDays(30));
    }

    private function hasWhitePaperAccess(Request $request, int $whitePaperId): bool
    {
        $sessionIds = array_map('intval', (array) $request->session()->get('white_papers_access_ids', []));
        if (in_array($whitePaperId, $sessionIds, true)) {
            return true;
        }

        $email = strtolower(trim((string) $request->session()->get('case_studies_access_email', '')));
        if ($email === '') {
            return false;
        }

        $cachedIds = array_map('intval', (array) Cache::get($this->whitePaperAccessCacheKey($email), []));
        if (in_array($whitePaperId, $cachedIds, true)) {
            $request->session()->put('white_papers_access_ids', array_values(array_unique(array_merge($sessionIds, $cachedIds))));
            return true;
        }

        return false;
    }

    private function getGrantedWhitePaperIds(Request $request): array
    {
        $sessionIds = array_map('intval', (array) $request->session()->get('white_papers_access_ids', []));
        $email = strtolower(trim((string) $request->session()->get('case_studies_access_email', '')));

        if ($email === '') {
            return array_values(array_unique($sessionIds));
        }

        $cachedIds = array_map('intval', (array) Cache::get($this->whitePaperAccessCacheKey($email), []));
        return array_values(array_unique(array_merge($sessionIds, $cachedIds)));
    }

    private function whitePaperAccessCacheKey(string $email): string
    {
        return 'white_paper_access:' . sha1(strtolower(trim($email)));
    }

    private function allCaseStudies(Request $request): Collection
    {
        if (!$this->isTableQueryable('industry_listings')) {
            return collect();
        }

        try {
            $query = DB::table('industry_listings')
                ->select($this->caseStudySelectColumns())
                ->orderByDesc('id');

            $industryFilters = $this->industryFilters();
            $industryParam = (string) $request->query('case_industry', $request->query('industry', ''));
            $industry = $this->normalizedIndustryKey($industryParam)
                ?? Str::slug(Str::lower($industryParam));
            $hasActiveFilter = false;
            if ($industry !== '' && array_key_exists($industry, $industryFilters)) {
                $hasActiveFilter = true;
                $industryLabel = trim((string) $industryFilters[$industry]);
                $industryTerms = array_values(array_unique(array_filter(array_map(
                    static fn ($term) => Str::lower(trim((string) $term)),
                    array_merge(
                        [$industryLabel, str_replace('-', ' ', $industry), $industry],
                        $this->industryQueryTerms($industry)
                    )
                ))));

                $query->where(function ($inner) use ($industryLabel, $industryTerms) {
                    if ($industryLabel !== '') {
                        $inner->orWhereRaw('LOWER(TRIM(category)) = ?', [Str::lower($industryLabel)]);
                    }

                    foreach ($industryTerms as $term) {
                        $inner->orWhere('category', 'like', '%' . $term . '%')
                            ->orWhere('body', 'like', '%' . $term . '%');
                    }
                });
            }

            $topic = (string) $request->query('case_topic', $request->query('topic', ''));
            if ($topic !== '' && array_key_exists($topic, $this->topicFilters())) {
                $hasActiveFilter = true;
                $terms = match ($topic) {
                    'fabric-data' => ['Fabric', 'Power BI', 'data', 'analytics'],
                    'power-platform' => ['Power Platform', 'Power Apps', 'Power Automate', 'Power Pages'],
                    'ai-cognitive-services' => ['AI', 'Copilot', 'Cognitive', 'agent'],
                    'sharepoint-collaboration' => ['SharePoint', 'Teams', 'collaboration'],
                    default => [$this->topicFilters()[$topic]],
                };
                $query->where(function ($inner) use ($terms) {
                    foreach ($terms as $term) {
                        $inner->orWhere('category', 'like', '%' . $term . '%')
                            ->orWhere('body', 'like', '%' . $term . '%');
                    }
                });
            }

            return $query->get();
        } catch (QueryException $e) {
            if ($this->isMissingTableException($e)) {
                Log::warning('Case studies table unavailable in database engine', [
                    'table' => 'industry_listings',
                    'error' => $e->getMessage(),
                ]);

                return collect();
            }

            throw $e;
        }
    }

    private function allWhitePapers(Request $request): Collection
    {
        if (!$this->isTableQueryable('white_paper')) {
            return $this->whitePaperSampleCollection();
        }

        try {
            $query = DB::table('white_paper')
                ->select($this->whitePaperSelectColumns())
                ->orderByDesc('id');

            if ((clone $query)->count() === 0) {
                return $this->whitePaperSampleCollectionForRequest($request);
            }

            $searchableColumns = $this->whitePaperSearchColumns();
            $topic = (string) $request->query('white_topic', '');
            $hasActiveFilter = false;
            if ($topic !== '' && array_key_exists($topic, $this->topicFilters()) && !empty($searchableColumns)) {
                $hasActiveFilter = true;
                $terms = $this->whitePaperTopicTerms($topic);

                $query->where(function ($inner) use ($searchableColumns, $terms) {
                    foreach ($terms as $term) {
                        $needle = Str::lower((string) $term);
                        foreach ($searchableColumns as $column) {
                            $inner->orWhere($column, 'like', '%' . $needle . '%');
                        }
                    }
                });
            }

            return $query->get();
        } catch (QueryException $e) {
            if ($this->isMissingTableException($e)) {
                Log::warning('White papers table unavailable in database engine', [
                    'table' => 'white_paper',
                    'error' => $e->getMessage(),
                ]);

                return $this->whitePaperSampleCollectionForRequest($request);
            }

            throw $e;
        }
    }

    private function isTableQueryable(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (\Throwable $e) {
            Log::warning('Database table unavailable during schema check', [
                'table' => $table,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function safeHasColumn(string $table, string $column): bool
    {
        try {
            return Schema::hasTable($table) && Schema::hasColumn($table, $column);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function whitePaperSearchColumns(): array
    {
        $columns = [];
        foreach (['title', 'body', 'meta_description', 'slug', 'category', 'topic', 'industry'] as $column) {
            if ($this->safeHasColumn('white_paper', $column)) {
                $columns[] = $column;
            }
        }

        return $columns;
    }

    private function industryQueryTerms(string $industry): array
    {
        return match ($industry) {
            'healthcare' => ['Healthcare', 'health', 'Swope', 'UNMC', 'patient', 'medical'],
            'government-public-sector' => ['Government', 'Public Sector', 'State & Local Government', 'city', 'county', 'agency', 'municipal', 'Plano', 'ISD'],
            'energy-oil-gas' => ['Energy', 'Oil & Gas', 'Oil and Gas', 'utility', 'utilities', 'Sage', 'Butte'],
            'legal-social-services' => ['Legal', 'Social Services', 'social', 'nonprofit', 'community', 'Swope'],
            'transportation-logistics' => ['Transportation', 'Logistics', 'supply chain', 'fleet', 'shipping', 'freight', 'MHC'],
            'agriculture-cannabis' => ['Agriculture', 'agri', 'farming', 'farm', 'Cannabis', 'cultivation'],
            'higher-education' => ['Higher Education', 'Education', 'university', 'college', 'academic', 'UT Dallas'],
            'financial-services' => ['Financial Services', 'finance', 'banking', 'bank', 'OZK'],
            default => [$this->industryFilters()[$industry] ?? $industry, str_replace('-', ' ', $industry)],
        };
    }

    private function isMissingTableException(QueryException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'sqlstate[42s02]')
            || str_contains($message, 'base table or view not found')
            || str_contains($message, "doesn't exist in engine")
            || str_contains($message, 'error 1932');
    }

}
