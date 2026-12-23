# 10. Running behind a reverse proxy

*Chapter 10 of 11 in [the Intakt user guide](README.md).*

## From the sofa

A review is running on your desk machine, and you want to watch it from your laptop on the sofa. The dashboard answers only `localhost`. A reverse proxy, a small web server in front of Intakt, can give it a name on your network, such as `http://intakt.lan`.

The dashboard has no login, so anyone who reaches that name can act. Do this only on a network you trust.

## Give it a name

1. Make `intakt.lan` point to the machine that runs Intakt, in your router's DNS or in the hosts file of each device.
2. In `.env.local` in your clone (create the file if you have none), add these two lines:

   ```
   DASHBOARD_HOSTS=intakt.lan
   MERCURE_PUBLIC_URL=http://intakt.lan/.well-known/mercure
   ```

   The first lets the dashboard answer that name. The second tells the browser where live updates come from. If your proxy listens on another port, such as 8080, write `intakt.lan:8080` in both.
3. Run `docker compose up -d --wait` again, so Intakt reads them.
4. Start your proxy on the same machine, where Intakt's port 7781 is open. It must:
   - send every path to `localhost:7781`,
   - keep the `Host` header as the browser sent it,
   - pass `/.well-known/mercure` on as it arrives: no buffering, no compression, no time limit on the open connection.
5. Open `http://intakt.lan` on your laptop. The board changes by itself, without a reload.

Any reverse proxy that does this works. One example, with [Caddy](https://caddyserver.com):

```
caddy reverse-proxy --from http://intakt.lan --to localhost:7781
```

## Good to know

- Pages you open at `http://localhost:7781` still load, but get no live updates: they now point to `intakt.lan`.
- Use plain `http://`. A proxy that adds `https://` in front is not supported yet: the buttons would be refused.
- A red line "Live updates can't connect." names the value `MERCURE_PUBLIC_URL` should have. Set it, run step 3 and reload.

The [user manual](../reference/user-manual.md#behind-a-reverse-proxy) covers a plain `docker run` and what the health check does.

## The end of the day

You started the morning with an agent that said "done". You end it with a panel from two labs, an owl that keeps the list short, and an agent that runs the loop for you and stops by clear rules. Every detail you skipped today waits in the [complete reference](../reference/user-manual.md).

Next: [Giving Intakt a share of your tasks](11-giving-intakt-a-labelled-share.md)
