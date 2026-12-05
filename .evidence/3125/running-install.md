# Issue #3125: verdict rows from a running install on SQLite

The install ran from this branch's head with a fresh SQLite database per case: `doctrine:migrations:migrate`, the web app on `localhost:18766` (`php -d variables_order=EGPCS -S ... public/index.php`, it serves the review MCP server), one `messenger:consume async` worker, and `intakt:review` on a scratch repository's `change` branch.

`openai_compatible` pointed at `fake-router.php.txt` (kept as text so no gate parses it) (`OPENAI_COMPATIBLE_BASE_URL=http://localhost:18765/v1`, a placeholder key) with the project in `intakt.yaml`: tier `strong` on `moonshotai/Kimi-K3.1-Pro:deepinfra`, substitute `moonshotai/Kimi-K3.1-Pro:together`. `APP_SECRET` and `MERCURE_JWT_SECRET` were set to throwaway values (not shown). Caches and cache pools were cleared before each case, so no pin cooldown carried over.

The fake router answers 429 for the `:deepinfra` pin when its mode file says `limit`, else an approving verdict. Its streamed answer is cut on purpose (only the first 20 characters), because its stream was not read as a structured verdict; the vendor's own unstreamed retry of a cut stream then gets the plain JSON answer, on the same model.

## Normal case (mode `normal`)

```
approve (round 1 counted)
strong reviewer: approve, 0 findings counted
/v1/v1/chat/completions moonshotai/Kimi-K3.1-Pro:deepinfra stream
/v1/v1/chat/completions moonshotai/Kimi-K3.1-Pro:deepinfra plain
verdict_received {"round":"01a24831-457d-7227-a412-dd2122d4993b","reviewer":"01a24831-457d-76f7-a412-dd2122ebf217","role":"correctness","tier":"strong","decision":"approve","findings":0,"mode":"live"}
```

## Fallback case (mode `limit`)

```
approve (round 1 counted)
strong reviewer: approve, 0 findings counted
/v1/v1/chat/completions moonshotai/Kimi-K3.1-Pro:deepinfra stream
/v1/v1/chat/completions moonshotai/Kimi-K3.1-Pro:together stream
/v1/v1/chat/completions moonshotai/Kimi-K3.1-Pro:together plain
verdict_received {"round":"01a24833-1dbb-77ea-932f-e9a57adcefe2","reviewer":"01a24833-1dbb-7cd6-932f-e9a57b8fc5e3","role":"correctness","tier":"strong","decision":"approve","findings":0,"mode":"live","fallback_model":"moonshotai\/Kimi-K3.1-Pro:together","fallback_for":"moonshotai\/Kimi-K3.1-Pro:deepinfra"}
```

The router lines are the fake router's request log; the `verdict_received` lines are from `php bin/console intakt:ledger:events`.
