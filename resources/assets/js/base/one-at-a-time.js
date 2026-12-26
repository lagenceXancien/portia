/** A request that never ends must not hold the next ones. */
const PATIENCE = 20000;

/**
 * One look at a time. Asked for again meanwhile, it looks once more after this one: the answer is then newer than the
 * question, and what moves faster than the network never keeps the page from being up to date.
 */
export function oneAtATime(look) {
    let looking = null;
    let next = null;

    return function refresh() {
        if (looking) {
            return next ??= looking.catch(() => {}).then(() => {
                next = null;
                return refresh.call(this);
            });
        }
        let timer;
        const patience = new Promise((done) => { timer = setTimeout(done, PATIENCE); });
        looking = Promise.race([look.call(this), patience]).finally(() => {
            clearTimeout(timer);
            looking = null;
        });
        return looking;
    };
}
