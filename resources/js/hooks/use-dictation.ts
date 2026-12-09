import { useCallback, useEffect, useRef, useState } from 'react';

/** The browser's speech recognition (Chrome and Edge; Safari as webkit). Not in TypeScript's DOM types yet. */
type Recognition = {
    lang: string;
    continuous: boolean;
    interimResults: boolean;
    start: () => void;
    stop: () => void;
    onresult: ((e: { resultIndex: number; results: ArrayLike<{ isFinal: boolean; 0: { transcript: string } }> }) => void) | null;
    onerror: ((e: { error: string }) => void) | null;
    onend: (() => void) | null;
};
type RecognitionCtor = new () => Recognition;

function recognitionCtor(): RecognitionCtor | null {
    if (typeof window === 'undefined') return null;
    const w = window as unknown as { SpeechRecognition?: RecognitionCtor; webkitSpeechRecognition?: RecognitionCtor };
    return w.SpeechRecognition ?? w.webkitSpeechRecognition ?? null;
}

const errors: Record<string, string> = {
    'not-allowed': 'Microphone blocked. Allow it in the browser’s address bar, then try again.',
    'service-not-allowed': 'Microphone blocked. Allow it in the browser’s address bar, then try again.',
    'audio-capture': 'No microphone found.',
    network: 'Voice typing needs an internet connection.',
};

/** Spoken punctuation ("full stop", "comma", "new paragraph") into the marks themselves. */
export function punctuate(spoken: string): string {
    return spoken
        .replace(/\s*\b(full stop|period)\b/gi, '.')
        .replace(/\s*\bcomma\b/gi, ',')
        .replace(/\s*\bquestion mark\b/gi, '?')
        .replace(/\s*\bexclamation mark\b/gi, '!')
        .replace(/\s*\bcolon\b/gi, ':')
        .replace(/\s*\bsemicolon\b/gi, ';')
        .replace(/\s*\bnew paragraph\b\s*/gi, '\n\n')
        .replace(/\s*\bnew line\b\s*/gi, '\n')
        .replace(/([.!?]\s+|\n)([a-z])/g, (_, p: string, c: string) => p + c.toUpperCase())
        .trim();
}

/**
 * Voice typing: speak and the words are typed in. Finished phrases go to onText; what is
 * still being heard is in `hearing`. Keeps listening through pauses until stopped.
 */
export function useDictation(onText: (text: string) => void) {
    const [listening, setListening] = useState(false);
    const [hearing, setHearing] = useState('');
    const [error, setError] = useState<string | null>(null);
    const rec = useRef<Recognition | null>(null);
    const wanted = useRef(false);
    const send = useRef(onText);
    send.current = onText;

    const supported = recognitionCtor() !== null;

    const stop = useCallback(() => {
        wanted.current = false;
        rec.current?.stop();
        setListening(false);
        setHearing('');
    }, []);

    const start = useCallback(() => {
        const Ctor = recognitionCtor();
        if (!Ctor) return;
        setError(null);
        const r = new Ctor();
        r.lang = 'en-GB';
        r.continuous = true;
        r.interimResults = true;
        r.onresult = (e) => {
            let interim = '';
            for (let i = e.resultIndex; i < e.results.length; i++) {
                const res = e.results[i];
                if (res.isFinal) send.current(punctuate(res[0].transcript));
                else interim += res[0].transcript;
            }
            setHearing(interim.trim());
        };
        r.onerror = (e) => {
            if (e.error === 'no-speech' || e.error === 'aborted') return;
            setError(errors[e.error] ?? 'Voice typing stopped. Try again.');
            wanted.current = false;
        };
        // Chrome stops after a long silence: carry on until the person presses stop.
        r.onend = () => {
            if (wanted.current) {
                try {
                    r.start();
                    return;
                } catch {
                    /* fall through */
                }
            }
            setListening(false);
            setHearing('');
        };
        rec.current = r;
        wanted.current = true;
        r.start();
        setListening(true);
    }, []);

    useEffect(() => () => stop(), [stop]);

    return { supported, listening, hearing, error, start, stop };
}
