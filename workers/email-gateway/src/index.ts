export default {
    fetch(request: Request): Response {
        const url = new URL(request.url);

        if (request.method === 'GET' && url.pathname === '/api/v1/health') {
            return Response.json({ status: 'ok', delivery: 'disabled' }, {
                headers: { 'Cache-Control': 'no-store' },
            });
        }

        return new Response(null, { status: 404 });
    },
};
