{{-- Signature spaces of the PDF ($signatures: list of {role, name}). --}}
<section class="signatures">
    @foreach ($signatures as $signature)
        <div class="signature">
            <div class="line">
                <div class="role">{{ $signature['role'] }}</div>
                <div class="name">{{ $signature['name'] ?? 'Nombre y firma' }}</div>
                <div class="date">Fecha: ____ / ____ / ________</div>
            </div>
        </div>
    @endforeach
</section>
