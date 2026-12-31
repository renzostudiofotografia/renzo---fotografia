@props(['url', 'floating' => false])

<a @class(['landing-whatsapp', 'landing-whatsapp--floating' => $floating, 'landing-whatsapp--inline' => ! $floating]) href="{{ $url }}" target="_blank" rel="noopener noreferrer">
    @include('pages.landing.icon', ['name' => 'whatsapp'])
    <span class="landing-whatsapp-label">{{ $floating ? 'WhatsApp' : 'Contactar por WhatsApp' }}</span>
</a>
