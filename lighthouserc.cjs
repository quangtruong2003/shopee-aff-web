module.exports = {
    ci: {
        collect: {
            url: [
                'https://hoantienshopee.online/',
                'https://hoantienshopee.online/ma-giam-gia',
                'https://hoantienshopee.online/san-deal',
                'https://hoantienshopee.online/lich-su-gia-san-pham',
                'https://hoantienshopee.online/check-gia',
                'https://hoantienshopee.online/huong-dan',
            ],
            numberOfRuns: 3,
            settings: {
                onlyCategories: ['performance', 'accessibility', 'best-practices', 'seo'],
                chromeFlags: '--headless --no-sandbox',
            },
        },
        assert: {
            assertions: {
                'categories:seo': ['error', { minScore: 1, aggregationMethod: 'median' }],
                'categories:accessibility': ['error', { minScore: 0.95, aggregationMethod: 'median' }],
                'categories:best-practices': ['error', { minScore: 0.95, aggregationMethod: 'median' }],
                'categories:performance': ['error', { minScore: 0.95, aggregationMethod: 'median' }],
            },
        },
        upload: {
            target: 'filesystem',
            outputDir: '.lighthouseci/reports',
        },
    },
};
