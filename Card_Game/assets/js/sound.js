(function () {
    const cfg = window.AETHER_SOUND_CONFIG || {
        enabled: true,
        volume: 80,
        saveUrl: 'api/save_sound.php'
    };

    let ctx = null;

    function getCtx() {
        if (!cfg.enabled || Number(cfg.volume) <= 0) return null;
        if (!ctx) {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (AudioCtx) ctx = new AudioCtx();
        }
        if (ctx && ctx.state === 'suspended') {
            ctx.resume().catch(() => {});
        }
        return ctx;
    }

    function scaledPeak(base) {
        const volFactor = Math.max(0, Math.min(100, Number(cfg.volume) || 0)) / 100;
        return Math.max(0.0001, base * volFactor);
    }

    function playTone(freq, duration, type = 'triangle', delay = 0, peak = 0.12, endFreq = null) {
        const audio = getCtx();
        if (!audio) return;

        const t0 = audio.currentTime + delay;
        const osc = audio.createOscillator();
        const gain = audio.createGain();

        osc.type = type;
        osc.frequency.setValueAtTime(freq, t0);
        if (endFreq !== null) {
            osc.frequency.exponentialRampToValueAtTime(Math.max(24, endFreq), t0 + duration);
        }

        gain.gain.setValueAtTime(0.0001, t0);
        gain.gain.exponentialRampToValueAtTime(scaledPeak(peak), t0 + 0.006);
        gain.gain.exponentialRampToValueAtTime(0.0001, t0 + duration);

        osc.connect(gain);
        gain.connect(audio.destination);
        osc.start(t0);
        osc.stop(t0 + duration + 0.02);
    }

    // Zvok eksplozije (oster začetni pok + globok udarec + grmljav odmev)
    function playExplosionClash() {
        const audio = getCtx();
        if (!audio) return;

        const t0 = audio.currentTime;

        // 1. Globok udarni boben eksplozije
        playTone(140, 0.45, 'sine', 0.0, 0.28, 32);
        playTone(92, 0.55, 'triangle', 0.01, 0.22, 26);

        // 2. Hitri pok in šum eksplozije z dolgim nizkoprepustnim odmevom
        const duration = 0.72;
        const len = Math.max(1, Math.floor(audio.sampleRate * duration));
        const buf = audio.createBuffer(1, len, audio.sampleRate);
        const ch = buf.getChannelData(0);

        for (let i = 0; i < len; i++) {
            const progress = i / len;
            // Močan začetni udarec, nato postopno grmenje
            const envelope = Math.pow(1 - progress, 1.85);
            ch[i] = (Math.random() * 2 - 1) * envelope;
        }

        const src = audio.createBufferSource();
        src.buffer = buf;

        const lp = audio.createBiquadFilter();
        lp.type = 'lowpass';
        lp.frequency.setValueAtTime(1600, t0);
        lp.frequency.exponentialRampToValueAtTime(140, t0 + duration);
        lp.Q.value = 1.2;

        const gain = audio.createGain();
        gain.gain.setValueAtTime(scaledPeak(0.32), t0);
        gain.gain.exponentialRampToValueAtTime(0.0001, t0 + duration);

        src.connect(lp);
        lp.connect(gain);
        gain.connect(audio.destination);
        src.start(t0);
    }

    // Zvok uničenja karte (razpok + padajoči udarec)
    function playCardDestroy() {
        const audio = getCtx();
        if (!audio) return;

        const t0 = audio.currentTime;
        playTone(320, 0.14, 'sawtooth', 0.0, 0.14, 110);
        playTone(185, 0.28, 'triangle', 0.06, 0.18, 48);
        playTone(95, 0.36, 'sine', 0.10, 0.22, 30);

        const duration = 0.32;
        const len = Math.max(1, Math.floor(audio.sampleRate * duration));
        const buf = audio.createBuffer(1, len, audio.sampleRate);
        const ch = buf.getChannelData(0);

        for (let i = 0; i < len; i++) {
            const progress = i / len;
            ch[i] = (Math.random() * 2 - 1) * Math.pow(1 - progress, 2.2);
        }

        const src = audio.createBufferSource();
        src.buffer = buf;

        const bp = audio.createBiquadFilter();
        bp.type = 'bandpass';
        bp.frequency.setValueAtTime(950, t0);
        bp.frequency.exponentialRampToValueAtTime(220, t0 + duration);
        bp.Q.value = 1.5;

        const gain = audio.createGain();
        gain.gain.setValueAtTime(scaledPeak(0.22), t0);
        gain.gain.exponentialRampToValueAtTime(0.0001, t0 + duration);

        src.connect(bp);
        bp.connect(gain);
        gain.connect(audio.destination);
        src.start(t0);
    }

    window.AetherSound = {
        isEnabled() {
            return !!cfg.enabled && Number(cfg.volume) > 0;
        },
        setPreferences(enabled, volume, saveToServer = false) {
            cfg.enabled = !!enabled;
            if (typeof volume === 'number' && !Number.isNaN(volume)) {
                cfg.volume = Math.max(0, Math.min(100, Math.round(volume)));
            }
            if (saveToServer && cfg.saveUrl) {
                const params = new URLSearchParams();
                params.set('ajax', '1');
                params.set('sound_enabled', cfg.enabled ? '1' : '0');
                params.set('sound_volume', String(cfg.volume));
                fetch(cfg.saveUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: params.toString()
                }).catch(() => {});
            }
        },
        uiClick() {
            playTone(540, 0.06, 'sine', 0, 0.05, 620);
        },
        cardSelect() {
            playTone(580, 0.08, 'triangle', 0, 0.07, 680);
        },
        deployCard() {
            playTone(260, 0.12, 'triangle', 0, 0.11, 420);
            playTone(520, 0.12, 'sine', 0.06, 0.09);
        },
        returnCard() {
            playTone(440, 0.10, 'triangle', 0, 0.09, 300);
        },
        attackHit() {
            playExplosionClash();
        },
        cardDestroy() {
            playCardDestroy();
        },
        terrainShift() {
            playTone(220, 0.20, 'triangle', 0, 0.11, 340);
            playTone(340, 0.25, 'sine', 0.12, 0.10, 520);
        },
        turnEnd() {
            playTone(460, 0.11, 'triangle', 0, 0.09);
            playTone(620, 0.14, 'triangle', 0.08, 0.09);
        },
        victory() {
            playTone(523.25, 0.15, 'triangle', 0, 0.12);
            playTone(659.25, 0.15, 'triangle', 0.14, 0.12);
            playTone(783.99, 0.18, 'triangle', 0.28, 0.13);
            playTone(1046.5, 0.40, 'sine', 0.42, 0.14);
        },
        defeat() {
            playTone(360, 0.20, 'triangle', 0, 0.10, 300);
            playTone(300, 0.22, 'triangle', 0.20, 0.10, 250);
            playTone(240, 0.40, 'sine', 0.42, 0.11, 180);
        }
    };

    document.addEventListener('click', (e) => {
        if (e.target.closest('.tcg-card, .field-card')) {
            window.AetherSound.cardSelect();
            return;
        }
        const btn = e.target.closest('button, .btn, a.btn-hud-exit');
        if (btn && !btn.disabled) {
            window.AetherSound.uiClick();
        }
    }, true);
})();