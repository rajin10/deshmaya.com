@extends('layouts.app')
@section('title', 'Share Your Story')
@section('robots', 'noindex, follow')
@section('description', 'Submit a practical story or insight for review by the Desh Maya Journal editorial team.')
@section('content')
@php($selectedCoverKey = array_key_exists(old('journal_image_key', ''), $imageOptions) ? old('journal_image_key') : 'quality-inspection')
<x-page-banner
    class="page-banner--journal"
    eyebrow="Write for the Desh Maya Journal"
    breadcrumbTitle="Share your story"
    title="Your insight can move trade forward."
    subtitle="Share a practical lesson from sourcing, quality, packaging or export. Every story is reviewed by our team before publication."
    ctaText="Start your submission"
    ctaUrl="#blog-submission-form"
    image="/images/how-we-export/quality-inspection.png"
/>

<section class="blog-submit-section">
    <div class="container-shell blog-submit-layout">
        <div class="form-panel blog-submit-panel" id="blog-submission-form">
            <div class="form-panel__heading">
                <p class="eyebrow">Reader submissions</p>
                <h2>Tell us what you’ve learned</h2>
                <p>Send a useful, original article for our editorial team to review. It will stay private until approved.</p>
            </div>

            @if (session('status'))
                <p role="status" class="form-alert form-alert--success">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <div role="alert" class="form-alert form-alert--error">Please review the highlighted fields and try again.</div>
            @endif

            <form method="POST" action="{{ route('blog.submit.store') }}" class="form-grid blog-submit-form" enctype="multipart/form-data">
                @csrf
                <div class="honeypot-field" aria-hidden="true">
                    <label for="blog-website">Leave this field empty</label>
                    <input id="blog-website" type="text" name="website" tabindex="-1" autocomplete="off">
                </div>

                <div class="form-field">
                    <label for="blog-author-name">Your name <span aria-hidden="true">*</span></label>
                    <input id="blog-author-name" name="author_name" value="{{ old('author_name') }}" required maxlength="180" autocomplete="name" placeholder="Your name" @error('author_name') aria-invalid="true" aria-describedby="blog-author-name-error" @enderror>
                    @error('author_name')<p class="field-error" id="blog-author-name-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="blog-author-email">Email <span aria-hidden="true">*</span></label>
                    <input id="blog-author-email" type="email" name="author_email" value="{{ old('author_email') }}" required maxlength="254" autocomplete="email" placeholder="you@example.com" @error('author_email') aria-invalid="true" aria-describedby="blog-author-email-error" @enderror>
                    <p class="field-hint">Your email is for editorial follow-up only; it won’t appear on the published article.</p>
                    @error('author_email')<p class="field-error" id="blog-author-email-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field form-field--full">
                    <label for="blog-title">Article title <span aria-hidden="true">*</span></label>
                    <input id="blog-title" name="title" value="{{ old('title') }}" required maxlength="180" placeholder="A clear, helpful headline" @error('title') aria-invalid="true" aria-describedby="blog-title-error" @enderror>
                    @error('title')<p class="field-error" id="blog-title-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="blog-category">Topic <span class="field-optional">optional</span></label>
                    <select id="blog-category" name="blog_category_id" @error('blog_category_id') aria-invalid="true" aria-describedby="blog-category-error" @enderror>
                        <option value="">Let the editorial team choose</option>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}" @selected((string) old('blog_category_id') === (string) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                    @error('blog_category_id')<p class="field-error" id="blog-category-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field form-field--full">
                    <label for="blog-excerpt">Short introduction <span aria-hidden="true">*</span></label>
                    <textarea id="blog-excerpt" name="excerpt" rows="3" required minlength="30" maxlength="600" placeholder="In a couple of sentences, tell readers what they’ll take away." @error('excerpt') aria-invalid="true" aria-describedby="blog-excerpt-error" @enderror>{{ old('excerpt') }}</textarea>
                    @error('excerpt')<p class="field-error" id="blog-excerpt-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field form-field--full">
                    <label for="blog-body">Your story <span aria-hidden="true">*</span></label>
                    <textarea id="blog-body" name="body" rows="14" required minlength="100" maxlength="50000" placeholder="Write your original article here. Separate paragraphs with a blank line." @error('body') aria-invalid="true" aria-describedby="blog-body-error" @enderror>{{ old('body') }}</textarea>
                    <p class="field-hint">Please submit original, practical guidance. We’ll format your paragraphs for the Journal.</p>
                    @error('body')<p class="field-error" id="blog-body-error">{{ $message }}</p>@enderror
                </div>
                <fieldset class="form-field form-field--full blog-cover-field" @error('journal_image_key') aria-describedby="blog-cover-choice-error" @enderror>
                    <legend>Give your story a cover</legend>
                    <p class="field-hint">Upload your own image, or use one from our export-process gallery. A custom upload will be used when provided.</p>
                    <label class="blog-upload-dropzone" x-data="{ previewUrl: null, fileName: '' }">
                        <input
                            id="blog-cover-image" class="blog-upload-dropzone__input" @error('cover_image') aria-invalid="true" aria-describedby="blog-cover-image-error" @enderror
                            type="file"
                            name="cover_image"
                            accept="image/jpeg,image/png,image/webp,image/avif"
                            aria-label="Upload an optional cover image"
                            @change="const file = $event.target.files[0]; if (previewUrl) URL.revokeObjectURL(previewUrl); previewUrl = file ? URL.createObjectURL(file) : null; fileName = file?.name ?? '';"
                        >
                        <span class="blog-upload-dropzone__empty" x-show="!previewUrl">
                            <span class="blog-upload-dropzone__icon" aria-hidden="true">↑</span>
                            <strong>Drop your cover image here</strong>
                            <span>or browse files on your device</span>
                            <small>JPG, PNG, WebP or AVIF · Up to 15 MB · 4K images welcome</small>
                        </span>
                        <span class="blog-upload-dropzone__preview" x-cloak x-show="previewUrl">
                            <img :src="previewUrl" alt="Selected cover image preview">
                            <span><strong x-text="fileName"></strong><small>Click to choose a different image</small></span>
                        </span>
                    </label>
                    <p class="field-hint">Your cover stays private while the story is reviewed, and only appears publicly if approved.</p>
                    @error('journal_image_key')<p class="field-error" id="blog-cover-choice-error">{{ $message }}</p>@enderror
                    @error('cover_image')<p class="field-error" id="blog-cover-image-error">{{ $message }}</p>@enderror
                    <details class="blog-cover-library">
                        <summary>Or choose a Desh Maya export-process image</summary>
                        <div class="blog-image-choices">
                            @foreach($imageOptions as $key => $option)
                                <label class="blog-image-choice">
                                    <input type="radio" name="journal_image_key" value="{{ $key }}" @checked($selectedCoverKey === $key) required>
                                    <span class="blog-image-choice__card">
                                        <x-picture :src="$option['image']" :alt="$option['label']" />
                                        <span>{{ $option['label'] }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </details>
                </fieldset>
                <div class="form-field form-field--full blog-rights-field">
                    <input id="blog-rights-confirmation" type="checkbox" name="rights_confirmation" value="1" @checked(old('rights_confirmation')) required @error('rights_confirmation') aria-invalid="true" aria-describedby="blog-rights-confirmation-error" @enderror>
                    <label for="blog-rights-confirmation">I confirm I have the right to submit this story and cover image, and I agree to editorial review before publication. <span aria-hidden="true">*</span></label>
                    @error('rights_confirmation')<p class="field-error" id="blog-rights-confirmation-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field--full blog-submit-actions">
                    <button type="submit" class="button button--primary">Send for editorial review <span aria-hidden="true">→</span></button>
                    <span>Your article won’t go live unless our team approves it.</span>
                </div>
            </form>
        </div>

        <aside class="blog-submit-aside">
            <p class="eyebrow">A thoughtful review</p>
            <h2>What happens next?</h2>
            <ol>
                <li><span>01</span><div><strong>You send your story</strong><p>Your submission is saved privately for our editors.</p></div></li>
                <li><span>02</span><div><strong>Our team reviews it</strong><p>We check relevance, clarity and originality before making a decision.</p></div></li>
                <li><span>03</span><div><strong>Approved stories go live</strong><p>If published, your name and article appear in the Desh Maya Journal.</p></div></li>
            </ol>
            <div class="blog-submit-aside__note">
                <strong>Helpful topics</strong>
                <p>Export preparation, product quality, packaging, sourcing and lessons from international trade.</p>
            </div>
        </aside>
    </div>
</section>
@endsection
