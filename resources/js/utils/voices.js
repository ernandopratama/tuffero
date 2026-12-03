// Pilihan suara narasi (D-177) untuk SegmentedControl. Saldo ElevenLabs rendah (dilaporkan laptop editor) = suara ElevenLabs dikunci,
// supaya video baru tidak berhenti di tengah karena kredit habis (pelajaran kredit 3 Des 2026).
export function voiceOptions(voices, balance) {
    return Object.entries(voices ?? {}).map(([value, v]) => {
        const locked = Boolean(balance?.low) && v.provider === 'ElevenLabs';
        return {
            value,
            label: `${v.label}, ${v.gender.toLowerCase()}`,
            hint: locked ? `${v.provider}. Kredit hampir habis.` : `${v.provider}. ${v.hint}`,
            fa: v.gender === 'Cowok' ? 'mars' : 'venus',
            disabled: locked,
        };
    });
}

/** Suara awal formulir baru: bawaan, atau suara pertama yang tidak dikunci bila bawaan terkunci. */
export function firstOpenVoice(voices, balance, fallback) {
    const options = voiceOptions(voices, balance);
    return options.find((o) => o.value === fallback && !o.disabled)?.value ?? options.find((o) => !o.disabled)?.value ?? fallback;
}
