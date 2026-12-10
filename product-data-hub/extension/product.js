const productIdentity = (value) => {
    const url = new URL(value);
    if (url.protocol !== 'https:' || !['shopee.vn', 'www.shopee.vn'].includes(url.hostname)) return null;
    const match = url.pathname.match(/^\/(?:universal-link\/)?(?:product|opaanlp)\/([1-9]\d*)\/([1-9]\d*)\/?$/)
        || url.pathname.match(/-i\.([1-9]\d*)\.([1-9]\d*)\/?$/);
    return match ? { shop_id: match[1], item_id: match[2] } : null;
};

const readProduct = () => {
    const identity = productIdentity(location.href);
    if (!identity) return null;

    const read = (selector, attr) => {
        const element = document.querySelector(selector);
        return (attr ? element?.getAttribute(attr) : element?.textContent)?.trim() || null;
    };

    const canonical = read('link[rel=canonical]', 'href') || read('meta[property="og:url"]', 'content');
    if (canonical) {
        const page = productIdentity(new URL(canonical, location.origin));
        if (page?.item_id !== identity.item_id || page.shop_id !== identity.shop_id) return null;
    }

    const structured = [...document.querySelectorAll('script[type="application/ld+json"]')].flatMap((element) => {
        try {
            const data = JSON.parse(element.textContent);
            return [].concat(data?.['@graph'] || data || []);
        } catch {
            return [];
        }
    }).find((entry) => [].concat(entry?.['@type']).includes('Product'));
    const productTitle = read('[data-testid="product-title"]');
    const heading = document.querySelector('main h1, h1');
    const title = productTitle || heading?.textContent?.trim() || structured?.name;
    if (typeof title !== 'string' || !title.trim()) return null;

    const moneyPattern = /(?:₫|đ)\s*(\d+(?:[.,]\d{3})*)|(\d+(?:[.,]\d{3})*)\s*(?:₫|đ)/i;
    const priceRegion = heading?.closest('.product-briefing, [data-testid="product-detail"]')
        || heading?.parentElement?.parentElement?.parentElement;
    const priceNodes = [
        ...document.querySelectorAll('[data-testid="product-price"], [itemprop="price"], [class*="product-price"], [class*="productPrice"]'),
        ...[...(priceRegion?.querySelectorAll('span, div') || [])].filter((element) => element.childElementCount === 0),
    ];
    const displayedPrice = priceNodes.find((element) => element.getClientRects().length > 0
        && !element.closest('del, s') && !getComputedStyle(element).textDecorationLine.includes('line-through')
        && moneyPattern.test(element.textContent))?.textContent;
    const money = displayedPrice?.match(moneyPattern);
    const offer = [].concat(structured?.offers || [])[0];
    const priceText = money
        ? (money[1] || money[2]).replace(/[.,]/g, '')
        : (!offer?.priceCurrency || offer.priceCurrency === 'VND' ? offer?.price ?? offer?.lowPrice : null)
            ?? read('meta[property="product:price:amount"]', 'content');
    const price = priceText == null || priceText === '' ? null : Number(priceText);
    if (!canonical && !structured && !productTitle && !Number.isSafeInteger(price)) return null;

    const structuredImage = [].concat(structured?.image || [])[0];
    const image = read('[data-testid="product-image"] img, img[data-testid="product-image"], img[itemprop="image"]', 'src')
        || (typeof structuredImage === 'string' ? structuredImage : structuredImage?.url)
        || read('meta[property="og:image"]', 'content');
    let imageUrl;
    if (image) {
        try {
            const url = new URL(image, location.origin);
            if (url.protocol === 'https:' && url.href.length <= 500) imageUrl = url.href;
        } catch {
            // Keep the stored image if this tab does not expose a usable URL.
        }
    }

    const links = [...document.querySelectorAll('a[href]')];
    const viewShop = links.find((element) => /^xem (shop|cửa hàng)$/i.test(element.textContent.trim()));
    const shopLink = links.find((element) => {
        const matchesShop = element.origin === location.origin && element.pathname?.replace(/\/$/, '') === '/shop/' + identity.shop_id;
        const sameShopLink = viewShop && element !== viewShop && element.href === viewShop.href;
        return (matchesShop || sameShopLink) && element.getClientRects().length > 0
            && !/^(xem shop|xem cửa hàng|shop)?$/i.test(element.textContent.trim());
    });
    const shop = read('[data-testid="shop-name"], [data-testid="seller-name"], .page-product__shop [class*="shop-name"]')
        || shopLink?.textContent.trim() || structured?.seller?.name || offer?.seller?.name;

    return {
        ...identity,
        country: 'vn',
        product_name: title.trim().slice(0, 500),
        image_url: imageUrl,
        price_vnd: Number.isSafeInteger(price) && price >= 0 ? price : undefined,
        shop_name: typeof shop === 'string' && shop.trim() ? shop.trim().slice(0, 255) : undefined,
    };
};
