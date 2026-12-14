import { createHmac, timingSafeEqual } from 'node:crypto';
import { connect } from 'node:net';

export const CONSOLE_PATH = '/admin/shopee-worker-console/socket';
export const CONSOLE_ORIGIN = 'https://hoantienshopee.online';
export function grantVerifier(token, now = () => Math.floor(Date.now()/1000)) {
    const used = new Map();
    return value => {
        if (typeof value !== 'string') return false;
        const match = /^(\d{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/.exec(value);
        if (!match) return false;
        const [, expires, nonce, mac] = match, time = now();
        for (const [key, until] of used) if (until < time) used.delete(key);
        if (+expires < time || +expires > time+30 || used.has(nonce) || used.size >= 1000) return false;
        const expected = createHmac('sha256', token).update('lg-console:'+expires+'.'+nonce).digest();
        if (!timingSafeEqual(expected, Buffer.from(mac,'hex'))) return false;
        used.set(nonce,+expires);
        return true;
    };
}

// Only the private RFB Unix socket is forwarded. No arbitrary address or port,
// no clipboard logging, no session secrets or screenshot persistence.
export function attachConsole({server, WebSocketServer, token, socketPath, allowed}) {
    const verify = grantVerifier(token);
    const wss = new WebSocketServer({noServer:true,maxPayload:1024*1024,perMessageDeflate:false});
    let active;
    function close() { active?.terminate(); active=undefined; }
    server.on('upgrade',(req,socket,head)=>{
        if (req.url!==CONSOLE_PATH || req.headers.origin!==CONSOLE_ORIGIN || !allowed()
            || active || !verify(req.headers['x-shopee-console-grant'])) {
            socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');
            return;
        }
        wss.handleUpgrade(req,socket,head,ws=>{
            active=ws;
            const rfb=connect({path:socketPath});
            let done=false;
            const finish=()=>{if(done)return;done=true;clearInterval(poll);clearTimeout(expire);rfb.destroy();if(active===ws)active=undefined;ws.terminate();};
            const poll=setInterval(()=>{if(!allowed())finish();},500);
            const expire=setTimeout(finish,5*60*1000);
            rfb.on('data', data=>{
                if(ws.readyState!==1||ws.bufferedAmount>4*1024*1024){finish();return;}
                ws.send(data,{binary:true});
            });
            ws.on('message',(data,isBinary)=>{
                if(!isBinary||!allowed()||rfb.writableLength>1024*1024){finish();return;}
                rfb.write(data);
            });
            ws.on('close',finish);ws.on('error',finish);
            rfb.on('error',finish);rfb.on('close',finish);
        });
    });
    return close;
}
