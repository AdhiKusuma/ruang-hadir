(() => {
    // Give the GPS time to refine its first fix, without leaving a watcher running.
    window.getFreshAttendancePosition = () => new Promise((resolve, reject) => {
        const geolocation = navigator.geolocation;
        if (!geolocation) {
            reject(new Error('Perangkat ini tidak menyediakan lokasi.'));
            return;
        }
        const startedAt = Date.now();
        let watchId;
        let settled = false;
        let best = null;
        let samples = 0;
        const finish = (error = null) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            if (watchId !== undefined) geolocation.clearWatch(watchId);
            if (error) reject(error);
            else if (best) resolve(best);
            else reject(new Error('Lokasi belum diterima. Periksa izin lokasi perangkat, lalu coba lagi.'));
        };
        const timer = setTimeout(() => finish(), 15000);
        try {
            watchId = geolocation.watchPosition((position) => {
                if (settled || position.timestamp < startedAt - 1000) return;
                const { latitude, longitude, accuracy } = position.coords;
                if (![latitude, longitude, accuracy].every(Number.isFinite) || accuracy < 0) return;
                samples += 1;
                if (!best || accuracy <= best.coords.accuracy) best = position;
                if (accuracy <= 15 || (samples >= 2 && accuracy <= 35)) finish();
            }, (error) => {
                if (error.code === 1) {
                    finish(new Error('Izin lokasi ditolak. Aktifkan izin lokasi untuk situs ini, lalu coba lagi.'));
                } else if (error.code === 3) {
                    finish();
                }
                // A temporary unavailable fix can recover before the deadline.
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
            if (settled) geolocation.clearWatch(watchId);
        } catch (error) {
            finish(error);
        }
    });
})();
