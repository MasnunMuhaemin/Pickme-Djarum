import { NoticeSheet } from '@/features/participant/components/ui';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';

/** Popup saat kiriman form ditahan pembatas (terlalu banyak permintaan dalam 1 menit). */
export function ThrottleNotice() {
    const message = (usePage().props.errors as Record<string, string> | undefined)?.throttle;
    const [closed, setClosed] = useState<string | null>(null);
    return (
        <NoticeSheet
            open={Boolean(message) && closed !== message}
            onClose={() => setClosed(message ?? null)}
            tone="warn"
            icon="!"
            stacked
            title="Tunggu sebentar"
            text={message ?? ''}
            primary={{ label: 'Oke' }}
        />
    );
}
