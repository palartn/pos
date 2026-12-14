<x-filament-panels::page>
    @php($url = $this->labelsUrl())

    {{ $this->form }}

    <div style="margin-top: 1rem; display: flex; gap: .75rem; align-items: center; flex-wrap: wrap">
        @if ($url)
            <a class="rp-btn" href="{{ $url }}" target="_blank" rel="noopener"
               style="display:inline-block;text-decoration:none">🖨️ طباعة الملصقات</a>
        @else
            <span class="rp-note">اختر صنفاً واحداً على الأقل لتفعيل الطباعة</span>
        @endif
        <span class="rp-note">يجب أن يكون للصنف باركود مسجّل. المقاسات مضبوطة للطابعات الحرارية ولورق A4 الملصق.</span>
    </div>
</x-filament-panels::page>
