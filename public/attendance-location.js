(() => {
    // Give the GPS time to refine its first fix, without leaving a watcher running.
    const locationError = (message, code) => Object.assign(new Error(message), { code });
    const acquirePosition = (useSingleFix = false, timeoutMs = 15000) => new Promise((resolve, reject) => {
        const geolocation = navigator.geolocation;
        if (!geolocation) {
            reject(locationError('Perangkat ini tidak menyediakan lokasi.', 0));
            return;
        }
        const startedAt = Date.now();
        let watchId;
        let settled = false;
        let best = null;
        const finish = (error = null) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            if (watchId !== undefined) geolocation.clearWatch(watchId);
            if (error) reject(error);
            else if (best) resolve(best);
            else reject(locationError('Lokasi belum diterima. Periksa izin lokasi perangkat, lalu coba lagi.', 3));
        };
        const timer = setTimeout(() => finish(), timeoutMs);
        try {
            const receivePosition = (position) => {
                if (settled || position.timestamp < startedAt - 1000) return;
                const { latitude, longitude, accuracy } = position.coords;
                if (![latitude, longitude, accuracy].every(Number.isFinite) || accuracy < 0) return;
                if (!best || accuracy <= best.coords.accuracy) best = position;
                if (accuracy <= 35) finish();
            };
            const receiveError = (error) => {
                if (error.code === 1) {
                    finish(locationError('Izin lokasi ditolak. Aktifkan izin lokasi untuk situs ini, lalu coba lagi.', 1));
                } else if (error.code === 3) {
                    finish();
                } else if (useSingleFix) {
                    finish(locationError('Lokasi belum tersedia. Pastikan lokasi perangkat aktif, lalu coba lagi.', 2));
                }
                // A temporary unavailable fix can recover before the deadline.
            };
            const options = { enableHighAccuracy: true, timeout: timeoutMs, maximumAge: 0 };
            if (useSingleFix && typeof geolocation.getCurrentPosition === 'function') {
                geolocation.getCurrentPosition(receivePosition, receiveError, options);
            } else {
                watchId = geolocation.watchPosition(receivePosition, receiveError, options);
                if (settled) geolocation.clearWatch(watchId);
            }
        } catch (error) {
            finish(error);
        }
    });
    window.getFreshAttendancePosition = async ({ timeoutMs = 15000 } = {}) => {
        const firstTimeout = Math.max(3000, Math.min(15000, Number(timeoutMs) || 15000));
        try {
            return await acquirePosition(false, firstTimeout);
        } catch (error) {
            // Cold GPS starts may time out once. Retry once without a page reload;
            // never repeat a denied permission or use a cached position.
            if (![2, 3].includes(error.code)) throw error;
            return acquirePosition(true);
        }
    };
})();
