export class SlidingWindowRateLimiter {
    private timestamps: number[] = [];

    constructor(
        private readonly maxPerSecond: number,
        private readonly windowMs: number = 1000,
    ) {}

    public allow(now: number = Date.now()): boolean {
        const cutoff = now - this.windowMs;

        while (this.timestamps.length > 0 && this.timestamps[0] <= cutoff) {
            this.timestamps.shift();
        }

        if (this.timestamps.length >= this.maxPerSecond) {
            return false;
        }

        this.timestamps.push(now);

        return true;
    }
}
