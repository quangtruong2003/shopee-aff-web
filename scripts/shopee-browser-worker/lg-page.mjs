// Narrow adapter for the shared UI recognizer; Chromium is controlled over a pipe.
export function adaptPage(page) {
    return {
        url: () => page.url(),
        goto: (url, options) => page.goto(url, options),
        evaluate: (fn, arg) => page.evaluate(fn, arg),
        waitForTimeout: ms => new Promise(resolve => setTimeout(resolve, ms)),
        locator: selector => ({
            // LG Chromium types slowly through Puppeteer locator.fill and trips the 2s timeout.
            // Set the value through the native React-compatible setter instead, matching UIA.
            fill: (value, options = {}) => page.evaluate(({ selector, value }) => {
                const el = document.querySelector(selector);
                if (!el) {
                    throw new Error('field_missing');
                }
                const proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
                Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, value);
                el.dispatchEvent(new Event('input', {bubbles: true}));
                el.dispatchEvent(new Event('change', {bubbles: true}));
            }, {selector, value, timeout: options.timeout ?? 2000}),
            click: (options = {}) => page.locator(selector).setTimeout(options.timeout ?? 2000).click(),
            inputValue: () => page.$eval(selector, el => el.value),
        }),
    };
}
