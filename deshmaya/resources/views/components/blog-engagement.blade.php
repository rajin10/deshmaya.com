@props(['post', 'liked' => false, 'compact' => false])
@php
    $articleShareUrl = route('blog.show', $post->slug);
    $articleShareText = $post->title.' '.$articleShareUrl;
    $shareTitleId = 'blog-share-title-'.$post->getKey();
@endphp

<div {{ $attributes->class(['blog-engagement', 'blog-engagement--compact' => $compact]) }} data-blog-engagement>
    <x-blog-metrics :post="$post" />
    <div class="blog-engagement__actions">
        <div class="blog-engagement__controls">
            <form method="POST" action="{{ route('blog.like', $post->slug) }}" data-blog-like-form>
                @csrf
                <button
                    type="submit"
                    class="blog-engagement__button blog-engagement__like{{ $liked ? ' is-liked' : '' }}"
                    aria-pressed="{{ $liked ? 'true' : 'false' }}"
                    aria-label="{{ $liked ? 'Remove your like' : 'Like this article' }}"
                    data-blog-like-button
                >
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8l1.1 1.1L12 21l7.8-7.5 1.1-1.1a5.5 5.5 0 0 0-.1-7.8Z"/></svg>
                    <span @class(['sr-only' => $compact]) data-blog-like-label>{{ $liked ? 'Remove your like' : 'Like this article' }}</span>
                </button>
            </form>
            <button
                type="button"
                @class(['blog-engagement__button', 'blog-engagement__share' => true])
                aria-label="Share this article"
                data-blog-share
                data-share-url="{{ $articleShareUrl }}"
                data-share-title="{{ $post->title }}"
                data-share-text="{{ $post->excerpt }}"
                data-share-endpoint="{{ route('blog.share', $post->slug) }}"
                data-share-csrf="{{ csrf_token() }}"
            >
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.7 10.7 6.6-4.4m-6.6 7 6.6 4.4"/></svg>
                <span @class(['sr-only' => $compact])>Share</span>
            </button>
        </div>
        <dialog class="blog-share-dialog" data-blog-share-dialog aria-labelledby="{{ $shareTitleId }}">
            <div class="blog-share-dialog__content">
                <button type="button" class="blog-share-dialog__close" data-blog-share-close aria-label="Close share options">×</button>
                <p class="eyebrow">Pass it along</p>
                <h2 id="{{ $shareTitleId }}">Share this article</h2>
                <p>Choose an app or copy the link to share it anywhere.</p>
                <div class="blog-share-dialog__options">
                    <a href="https://wa.me/?text={{ rawurlencode($articleShareText) }}" target="_blank" rel="noopener noreferrer" data-blog-share-link>WhatsApp</a>
                    <a href="https://www.facebook.com/sharer/sharer.php?u={{ rawurlencode($articleShareUrl) }}" target="_blank" rel="noopener noreferrer" data-blog-share-link>Facebook</a>
                    <a href="https://twitter.com/intent/tweet?text={{ rawurlencode($post->title) }}&url={{ rawurlencode($articleShareUrl) }}" target="_blank" rel="noopener noreferrer" data-blog-share-link>X</a>
                    <a href="https://www.linkedin.com/sharing/share-offsite/?url={{ rawurlencode($articleShareUrl) }}" target="_blank" rel="noopener noreferrer" data-blog-share-link>LinkedIn</a>
                    <a href="https://t.me/share/url?url={{ rawurlencode($articleShareUrl) }}&text={{ rawurlencode($post->title) }}" target="_blank" rel="noopener noreferrer" data-blog-share-link>Telegram</a>
                    <a href="mailto:?subject={{ rawurlencode($post->title) }}&body={{ rawurlencode($articleShareUrl) }}" data-blog-share-link>Email</a>
                </div>
                <div class="blog-share-dialog__copy">
                    <label for="blog-share-url-{{ $post->getKey() }}">Article link</label>
                    <div>
                        <input id="blog-share-url-{{ $post->getKey() }}" type="url" value="{{ $articleShareUrl }}" readonly data-blog-share-url>
                        <button type="button" class="blog-engagement__button" data-blog-share-copy>Copy link</button>
                    </div>
                </div>
            </div>
        </dialog>
        <span class="blog-engagement__feedback" role="status" aria-live="polite" data-blog-engagement-feedback></span>
    </div>
</div>
