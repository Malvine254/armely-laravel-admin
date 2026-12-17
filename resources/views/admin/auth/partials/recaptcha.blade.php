@if (config('services.recaptcha.site_key'))
    <div class="form-group">
        <div class="recaptcha-viewport">
            <div class="g-recaptcha" data-sitekey="{{ config('services.recaptcha.site_key') }}"></div>
        </div>
        @error('g-recaptcha-response')<small class="text-danger d-block mt-2">{{ $message }}</small>@enderror
    </div>
    <style>
        .recaptcha-viewport { position: relative; width: 100%; min-width: 0; min-height: 78px; }
        .recaptcha-viewport .g-recaptcha { position: absolute; top: 0; left: 0; width: 304px; transform-origin: top left; }
    </style>
    <script>
        const recaptchaViewport = document.querySelector('.recaptcha-viewport');
        const recaptchaWidget = recaptchaViewport.querySelector('.g-recaptcha');
        const resizeRecaptcha = () => {
            const scale = recaptchaViewport.clientWidth / 304;
            recaptchaWidget.style.transform = `scale(${scale})`;
            recaptchaViewport.style.height = `${78 * scale}px`;
        };
        resizeRecaptcha();
        if (window.ResizeObserver) {
            new ResizeObserver(resizeRecaptcha).observe(recaptchaViewport);
        } else {
            window.addEventListener('resize', resizeRecaptcha);
        }
    </script>
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>
@else
    <div class="alert alert-danger">Verification is unavailable. Please contact support.</div>
@endif
