<?php
// ListingLab's product catalog: the AI services we offer, which file types each one takes,
// the target marketplaces, and the subscription plans. (This is the extra-credit "service offerings".)
declare(strict_types=1);

/** The four AI services. The service is picked automatically from the file's real type. */
function asset_services(): array
{
    return [
        'photo_listing' => [
            'label' => 'Photo to Listing',
            'short' => 'Photo',
            'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'],
            'blurb' => 'Upload a product photo. Get a title, description, tags, category, colors and a suggested price range.',
        ],
        'spec_sheet' => [
            'label' => 'Spec Sheet to Product Page',
            'short' => 'Spec sheet',
            'mimes' => ['application/pdf'],
            'blurb' => 'Upload a manufacturer PDF. Get a buyer-friendly summary, key features and a clean specs table.',
        ],
        'voice_listing' => [
            'label' => 'Voice Note to Listing',
            'short' => 'Voice note',
            'mimes' => ['audio/mpeg', 'audio/wav', 'audio/mp4', 'audio/ogg', 'audio/flac', 'audio/webm', 'audio/aac'],
            'blurb' => 'Describe your item out loud. Get a transcript plus a full listing draft.',
        ],
        'video_listing' => [
            'label' => 'Product Video to Listing',
            'short' => 'Video',
            'mimes' => ['video/mp4', 'video/quicktime', 'video/webm'],
            'blurb' => 'Upload a short walk-around clip. Get a listing that covers what the camera shows.',
        ],
    ];
}

/** Browsers and `file` disagree on some names (audio/x-wav vs audio/wav). Use one spelling. */
function normalize_mime(string $mime): string
{
    $mime = strtolower(trim(explode(';', $mime)[0]));
    $aliases = [
        'image/jpg' => 'image/jpeg', 'image/pjpeg' => 'image/jpeg',
        'audio/x-wav' => 'audio/wav', 'audio/wave' => 'audio/wav', 'audio/vnd.wave' => 'audio/wav',
        'audio/mp3' => 'audio/mpeg', 'audio/x-mpeg' => 'audio/mpeg',
        'audio/x-m4a' => 'audio/mp4', 'audio/m4a' => 'audio/mp4',
        'audio/x-flac' => 'audio/flac', 'audio/x-aac' => 'audio/aac',
        'video/x-m4v' => 'video/mp4', 'application/x-pdf' => 'application/pdf',
    ];
    return $aliases[$mime] ?? $mime;
}

/** Which service handles this file type, or null if we don't support it. */
function service_for_mime(string $mime): ?string
{
    $mime = normalize_mime($mime);
    foreach (asset_services() as $key => $service) {
        if (in_array($mime, $service['mimes'], true)) {
            return $key;
        }
    }
    return null;
}

/** Comma list for the file picker's accept="" attribute. */
function accepted_mime_list(): string
{
    return implode(',', array_merge(...array_map(fn($s) => $s['mimes'], array_values(asset_services()))));
}

/** Where the seller will post the listing. Changes the AI's title length and writing style. */
function marketplaces(): array
{
    return [
        'general'  => ['label' => 'Any marketplace', 'title_max' => 100, 'style' => 'clear and neutral'],
        'ebay'     => ['label' => 'eBay',            'title_max' => 80,  'style' => 'keyword-rich title with brand, model, size and condition first'],
        'etsy'     => ['label' => 'Etsy',            'title_max' => 140, 'style' => 'warm, story-driven, highlights handmade or vintage details'],
        'amazon'   => ['label' => 'Amazon',          'title_max' => 200, 'style' => 'factual, benefit-focused bullet-style features'],
        'shopify'  => ['label' => 'Shopify store',   'title_max' => 100, 'style' => 'on-brand product page copy with a short hook'],
        'facebook' => ['label' => 'Facebook Marketplace', 'title_max' => 100, 'style' => 'short, casual and local-pickup friendly'],
    ];
}

/** Subscription plans. Prices are shown for the business model; no real payments are taken in this demo. */
function plan_catalog(): array
{
    return [
        'free' => [
            'name' => 'Starter', 'price' => 0, 'monthly_assets' => 25, 'csv_export' => false,
            'features' => ['25 AI listings per month', 'Photo, PDF, voice and video services', 'Semantic search', 'Single seller'],
        ],
        'pro' => [
            'name' => 'Seller Pro', 'price' => 19, 'monthly_assets' => 500, 'csv_export' => true,
            'features' => ['500 AI listings per month', 'Everything in Starter', 'CSV export for bulk upload', 'Visual "find similar" search'],
        ],
        'business' => [
            'name' => 'Business', 'price' => 79, 'monthly_assets' => 5000, 'csv_export' => true,
            'features' => ['5,000 AI listings per month', 'Everything in Seller Pro', 'Team seats (coming soon)', 'API access (coming soon)'],
        ],
    ];
}

function plan_info(string $plan): array
{
    return plan_catalog()[$plan] ?? plan_catalog()['free'];
}
