// Narrow adapter for the shared UI recognizer; Chromium is controlled over a pipe.
export function adaptPage(page) {
    return {
        url: () => page.url(),
        goto: (url, options) => page.goto(url, options),
        evaluate: (fn, arg) => page.evaluate(fn, arg),
        waitForTimeout: ms => new Promise(resolve => setTimeout(resolve, ms)),
        locator: selector => ({
            fill: (value, options = {}) => page.locator(selector).setTimeout(options.timeout ?? 2000).fill(value),
            click: (options = {}) => page.locator(selector).setTimeout(options.timeout ?? 2000).click(),
            inputValue: () => page.$eval(selector, el => el.value),
        }),
    };
}
