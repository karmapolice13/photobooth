/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools */
/* exported boothCash */
/*
 * Paying with cash on the page of the booth, see "paying with cash" in docs/workflow.md. The server counts the money and
 * decides. This only shows it, tells the server what the page shows, and keeps the start locked until it is paid.
 */
// eslint-disable-next-line no-unused-vars
const boothCash = (function () {
    const ACTIVE_MS = 1000;
    const QUIET_MS = 5000;
    const api = {};
    const element = document.getElementById('cash');
    const stateText = element.querySelector('.cash__state');
    const bar = element.querySelector('.cash__bar > span');

    let getPage = null;
    let onMoney = null;
    let timer = null;
    let status = null;
    let isAsking = false;
    let askAgain = false;
    let printed = 0;
    let lastPage = '';

    // Until the first answer
    document.querySelector('.stage--start')?.classList.add('stage--unpaid');

    const format = (pesos) => '₱' + Number(pesos).toLocaleString('en-US');
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            photoboothTools.getTranslation(key)
        );
    const setText = (target, content) => {
        // Screen readers read only real changes.
        if (target && target.textContent !== content) {
            target.textContent = content;
        }
    };
    const countPrints = (number) => text('cash_prints' + (number === 1 ? '_one' : ''), number);

    const showStart = () => {
        const isPaid = api.isPaid();
        const { price, credit, missing, refused } = status;
        // Somebody has paid already, so only the next money is refused.
        const isClosed = !isPaid && !['busy', 'page', null].includes(refused);
        element.dataset.state = isClosed ? 'closed' : isPaid ? 'paid' : 'waiting';
        document.querySelector('.stage--start')?.classList.toggle('stage--unpaid', !isPaid);
        bar.style.width = Math.min(100, (status.visit ? 0 : credit / price) * 100) + '%';
        let content = text('cash_insert');
        if (isClosed) {
            content = text('cash_closed') + (credit > 0 ? ' ' + text('cash_kept', format(credit)) : '');
        } else if (status.visit) {
            content = text('wait_message');
        } else if (isPaid) {
            content =
                text('cash_paid', countPrints(status.prints)) +
                (missing === null ? '' : ' ' + text('cash_next', format(missing)));
        } else if (credit > 0) {
            content = text('cash_progress', format(credit), format(missing));
        }
        setText(stateText, content);
    };

    const showResult = () => {
        const more = document.querySelector('.cash-more');
        if (!more) {
            return;
        }
        more.hidden = !status.visit;
        const left = Math.max(0, status.prints - printed);
        const canPay = status.missing !== null && ['busy', 'page', null].includes(status.refused);
        setText(
            more,
            (left > 0 ? text('cash_left', countPrints(left)) : text('cash_used')) +
                (canPay ? ' ' + text('cash_next', format(status.missing)) : '')
        );
    };

    const ask = async () => {
        clearTimeout(timer);
        if (isAsking) {
            askAgain = true;

            return;
        }
        isAsking = true;
        const { page, camera } = getPage();
        lastPage = page;
        try {
            const { cash } = await photoboothTools.ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/cash.php',
                dataType: 'json',
                timeout: 5000,
                data: { action: 'status', page, camera: camera ? 1 : 0 }
            });
            if (cash) {
                api.use(cash);
            }
        } catch {
            photoboothTools.console.log('ERROR: The booth does not know how much was paid.');
        }
        isAsking = false;
        const isActive = askAgain || ['start', 'result'].includes(getPage().page);
        timer = setTimeout(ask, askAgain ? 0 : isActive ? ACTIVE_MS : QUIET_MS);
        askAgain = false;
    };

    api.use = (cash) => {
        const before = status;
        status = cash;
        showStart();
        showResult();
        if (before && cash.credit > before.credit && cash.visit === before.visit) {
            onMoney?.();
        }
        document.dispatchEvent(new CustomEvent('photobooth:cash', { detail: cash }));
    };

    /** Enough for a visit. Money of guests who are leaving does not count. */
    api.isPaid = () => status !== null && !status.visit && status.prints > 0;

    api.getStatus = () => status;

    /** Somebody wants to start without paying. */
    api.attention = () => {
        element.classList.remove('cash--attention');
        // Starts the movement again
        void element.offsetWidth;
        element.classList.add('cash--attention');
        ask();
    };

    /** How many prints of this visit are made, from the answer about the print limit */
    api.setRemaining = (remaining) => {
        if (status?.visit) {
            printed = Math.max(0, status.prints - remaining);
            showResult();
        }
    };

    /** The page shows something else now. */
    api.refresh = () => {
        if (getPage && getPage().page !== lastPage) {
            ask();
        }
    };

    /**
     * @param {Function} page Returns {page, camera} as in api/cash.php
     * @param {Function} money Runs after guests put in money
     */
    api.start = (page, money) => {
        getPage = page;
        onMoney = money;
        ask();
        // Between two requests, so a tap on the last coin does not wait.
        setInterval(api.refresh, 250);
    };

    return api;
})();
