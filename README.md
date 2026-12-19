# AssistantKit

A rules-first chat assistant for websites with a catalogue (property, shops, bikes…). Your own data answers first, **Claude** answers only what the rules can't, and every dead end asks for a name and email, so no lead is lost.

- Plain PHP 8.2+, no framework, no database needed to try it
- Never invents a price or a fact: unknown means "the team will confirm"
- AI is optional and only runs when nothing cheaper can answer

## How it works

```
visitor message
   ├── 1. capture   an email in the message becomes a lead
   ├── 2. cap       after N messages, hand over to a person
   ├── 3. repeat    the same question again gets a different reply
   ├── 4. rules     contact, hours, facts about the item on screen
   ├── 5. search    a stated filter ("2 bed in Marina"), from your catalogue
   ├── 6. Claude    optional; off-topic questions are declined first, for free
   └── 7. fallback  saves the question for your team and asks for an email
```

The first layer that can answer ends the turn, so the paid AI call runs only when nothing else could.

## Try it

```sh
git clone https://github.com/bilalraza61/assistantkit.git
cd assistantkit/demo/widget
php -S localhost:8099 server.php
```

Open http://localhost:8099 and chat with the bubble. Try "what is available in Dubai Marina?", open `?item=marina-2br` and ask "how much is it?", or type "Ahmed, ahmed@example.com".

Terminal tools:

```sh
php bin/demo.php             # scripted conversation
php bin/rules.php lint       # check a rules pack
php bin/rules.php cases      # replay 30 expected answers
vendor/bin/phpunit           # 107 tests, no network
```

## Add Claude (optional)

```sh
composer require anthropic-ai/sdk guzzlehttp/guzzle
```

```php
use AssistantKit\Anthropic\ClaudeModel;

$model = new ClaudeModel(getenv('ANTHROPIC_API_KEY'));                            // Claude Opus 5.5
$model = new ClaudeModel(getenv('ANTHROPIC_API_KEY'), model: 'claude-haiku-5-5');  // lowest cost
```

No SDK or no key means rules-only mode; nothing breaks. Claude searches your catalogue with the Kit's tools, at most 6 calls per message. The demo widget uses Claude automatically when `ANTHROPIC_API_KEY` is set.

## Use it on your site

A site supplies five things:

| | What | How |
|---|---|---|
| 1 | Your items | `Catalogue`, or generate one with `bin/kit-scaffold.php` |
| 2 | Chat memory | `PdoStore` (ready-made) |
| 3 | Where leads go | `PdoLeads` (ready-made) |
| 4 | The AI | `ClaudeModel`, your own `LanguageModel`, or `null` |
| 5 | Your words | `config/assistant.php` + a rules pack in `packs/` |

```php
$assistant = Assistant::fromConfig(
    root: __DIR__,
    catalogue: new ProductCatalogue(),
    store: $store,
    leads: $leads,
    model: new ClaudeModel(getenv('ANTHROPIC_API_KEY')),
);

$reply = $assistant->reply($chatId, $message, $itemSlug);
// $reply->text = what to show, $reply->kind = how it was answered ('rule:fact_price', 'ai', 'lead'…)
```

Your server should still limit message length and requests per visitor, and render replies as text, never HTML.

## Docs

- [RULES.md](RULES.md): write the rules and words for your site
- [INTEGRATION.md](INTEGRATION.md): connect it to a real app, step by step
- [TOOLS.md](TOOLS.md): add order tracking, stock checks, bookings (6 templates in `examples/tools/`)

## Project structure

```text
src/            the engine (rules, lead capture, tools, Claude adapter)
packs/          rules packs: property, bikes, a blank template
config/         brand, contacts, hours, limits
bin/            demo, rules checker, rules drafter, scaffolder
demo/widget/    runnable chat widget over fake data
examples/tools/ six tool templates
tests/          107 tests
```

## License

[MIT](LICENSE). Bring your own API key.
