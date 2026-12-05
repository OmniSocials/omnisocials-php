# OmniSocials PHP SDK

The official PHP SDK for OmniSocials: post, schedule, reply and report on 13 social platforms (Instagram, Facebook, LinkedIn, X, TikTok, YouTube, Threads, Pinterest, Bluesky, Mastodon, Google Business, Telegram and Discord) from one API. Guide: [omnisocials.com/sdk/php](https://omnisocials.com/sdk/php)

- No Composer dependencies, built on ext-curl and ext-json (PHP >= 8.1)
- Stripe-style resource objects with array params
- Automatic retries with exponential backoff, configurable timeouts
- Rich exception classes and a webhook signature verification helper
- PSR-4 autoloading, PSR-12 code style

## Installation

```bash
composer require omnisocials/omnisocials-php
```

## Quickstart

```php
use OmniSocials\Client;

$client = new Client(); // reads OMNISOCIALS_API_KEY from env
$post = $client->posts->create([
    'content' => 'Hello from the SDK',
    'channels' => ['instagram', 'linkedin'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
]);
```

## Authentication

Create an API key in the OmniSocials app under **Settings -> API Keys**. Keys start with `omsk_live_`. There are no test keys and no test mode: every key works on your real connected accounts. To try things safely, leave out `scheduled_at` so the post stays a draft (a draft never publishes on its own), or use a separate workspace with test accounts.

The client reads `OMNISOCIALS_API_KEY` from the environment, or you can pass it explicitly:

```php
$client = new Client(apiKey: 'omsk_live_...');
```

Constructing a client without a key throws an `OmniSocials\Exception\AuthenticationException` right away.

## Configuration

```php
$client = new Client(
    apiKey: 'omsk_live_...',
    baseUrl: 'https://api.omnisocials.com/v1', // default
    timeout: 30.0,   // per-request timeout in seconds (default 30)
    maxRetries: 2,   // automatic retries on 429 / 5xx / network errors (default 2)
);
```

Retries use exponential backoff (0.5s, 1s, 2s, ...) with jitter and honor the `Retry-After` header. Other 4xx responses are never retried. The ads calls that start or raise spend retry a 429 only (see [Ads](#ads)).

## Rate limits

The API allows **100 requests per minute** per API key. When you exceed it, the SDK retries automatically (respecting `Retry-After`); if retries are exhausted it throws a `RateLimitException` whose `getRetryAfter()` method returns the seconds to wait.

## Return values

Methods return the parsed response body as-is, decoded to associative arrays: single items come back as `['data' => [...]]`, lists as `['data' => [...], 'pagination' => [...]]`, and some responses carry extra sibling keys (media uploads include `compatibility`, PDF uploads include `slides` and `media_ids`, post create and update answers can include `warnings`: `x_url_post_credits`, `image_fit` and `ignored_fields`). Endpoints that respond `204 No Content` (deletes) return `null`.

## Posts

### Schedule a post

```php
$response = $client->posts->create([
    'content' => 'New drop this Friday',
    'channels' => ['instagram', 'facebook', 'linkedin'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
    'media_urls' => ['https://example.com/teaser.jpg'],
]);
echo $response['data']['id'] . ' ' . $response['data']['status'];
```

Omit `scheduled_at` to create a draft. Use `content` as an array for per-platform captions:

```php
$client->posts->create([
    'content' => [
        'default' => 'New drop this Friday',
        'x' => 'New drop this Friday. RT to spread the word',
    ],
    'channels' => ['instagram', 'x'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
]);
```

### Planned drafts

Pass `'draft' => true` with `scheduled_at` to store the post as a draft that keeps its time. It shows on the dashboard calendar at that slot with a dashed outline and the scheduler never publishes it: a person schedules it from the composer, or you do with `update()` and `'draft' => false`. Use it when an agent proposes a slot that a human should confirm. A draft is not allowed with `publish_now` or `approval_workflow_id` (`400 validation_error`). On `update()`, `'draft' => false` without `scheduled_at` is a `400 validation_error` when the draft has no time or its time is in the past (pass a new `scheduled_at` then), and `'draft' => true` on a scheduled post unschedules it while keeping the time.

```php
$proposal = $client->posts->create([
    'content' => 'Proposed for Friday morning',
    'channels' => ['instagram', 'linkedin'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
    'draft' => true,
]);
echo $proposal['data']['status'] . ' ' . $proposal['data']['schedule_at']; // draft, the time is kept

// The human agrees: schedule it at the time it already carries
$client->posts->update($proposal['data']['id'], ['draft' => false]);
```

### Comment-to-DM automations

Answer a keyword in an Instagram comment with a DM, once per person, with an optional public reply under the comment. Pass `'comment_dm_automation'` on `create()` (Instagram must be in `channels`) and the automation is bound to that post; it starts listening once the post is live. Needs the opt-in `automations:write` scope on the key. `$client->automations` manages the automations themselves (`list`, `get`, `create`, `update`, `delete`) and reads their activity and results (`listEvents`, `results`, `eventStory`, `automations:read`). On `update()`, `'comment_dm_automation'` as an array replaces the post's automation and `null` removes it. Instagram rules: one private reply per comment, within 7 days; OmniSocials caps sends at 700 DMs an hour per account, and an answer over the cap waits in a queue for up to a day.

```php
$post = $client->posts->create([
    'content' => 'Comment GUIDE and I will send you the link',
    'channels' => ['instagram'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
    'media_urls' => ['https://example.com/guide-cover.jpg'],
    'comment_dm_automation' => [
        'trigger' => ['keywords' => ['guide'], 'match' => 'word'],
        'actions' => [
            'dm' => ['text' => 'Here is the guide: https://example.com/guide'],
            'public_reply' => ['enabled' => true, 'variations' => ['Sent you a DM!', 'Check your inbox']],
        ],
        'limits' => ['max_sends' => 500],
    ],
]);
$automationId = $post['data']['comment_dm_automation']['id'];

// Later: who was answered, and why someone was skipped
$events = $client->automations->listEvents($automationId, ['outcome' => 'sent']);
print_r($events['counts']); // ['sent' => 12, 'skipped' => 3]
foreach ($events['data'] as $event) {
    echo $event['person']['username'] . ' ' . $event['outcome'] . ' ' . $event['reason_label'] . "\n";
}
```

The events response is `['data', 'counts', 'pagination']`, not the plain list: `counts` is the number of events per outcome (`sent`, `skipped`, `failed`, `pending`, `queued`, `opted_out`, `waiting`). An automation can also listen on a post published outside OmniSocials (`$client->automations->create(['instagram_media_id' => ..., 'actions' => ...])`), on the next post the workspace publishes (`'trigger' => ['scope' => 'next_post']`) or on every post (`'scope' => 'any'`), and on DMs and story replies (`'trigger' => ['kinds' => ['dm', 'story_reply'], ...]`).

`'match' => 'word'` (the default) takes the keyword as a whole word in the forms people write it: capitals, accents and fancy letters, longer letter runs like "guideee", a plural or a common ending like "guides". It never matches part of another word ("linkedin" does not match "link") and does not catch typos. An event that matched another form carries `$event['match']` (`['keyword' => 'link', 'word' => 'LINKS']`).

A link button under the DM (`'button'` in `'dm'`, Instagram and Facebook) sends the link as a button: `'title'` holds 1 to 20 characters, `'url'` is an `https://` address of up to 900 characters (an `http://` address is a `400 validation_error`; the answer carries the parsed address, so a space becomes `%20`). With a button the DM text holds 640 characters (else 1000). The button opens a short link on OmniSocials that counts the tap and forwards to your address (for 60 days after the DM and while your organisation has a plan; a link checker never counts), so `stats['linked']` counts the answers sent with a button and `stats['clicked']` the ones tapped (`stats['follow_up_clicks']` does the same for the follow-up's button when its address starts with `https://`; a link written in the DM text itself is never counted). Instagram shows the button on every answer; on Facebook a DM answer in Messenger has the button, while a comment answer carries the address on its own line under the text (not counted). X has no buttons in DMs: a button there is a `400 dm_button_not_supported`. On `update()`, `'button' => null` removes it and leaving it out keeps it. A post's `'comment_dm_automation'` takes no button: set it with `$client->automations->create()` or `update()` (a later post update keeps a stored one).

```php
$automation = $client->automations->create([
    'post_id' => '1024',
    'trigger' => ['keywords' => ['guide']],
    'actions' => [
        'dm' => [
            'text' => 'Here is the guide you asked for.',
            'button' => ['title' => 'Get the guide', 'url' => 'https://example.com/guide'],
        ],
    ],
]);

// Who tapped the button, and who wrote back within 7 days
$tapped = $client->automations->listEvents($automation['data']['id'], ['filter' => 'clicked']);
print_r($tapped['counts']); // ['sent' => 40, 'clicked' => 12, 'answered' => 5]
```

`$client->automations->results()` reads what an automation did in a period, step by step: `period` is `7d`, `30d` (default) or `all`, and `time_zone` (an IANA name, default UTC) sets the days of the series. Each day of `series` has one count per step (`sent`, `clicked`, `commented`, `answered`, `not_sent`, `tapped`, `got_link`, `follow_ups`), and `posts` lists the posts that went live through OmniSocials on the automation's channel in the period (at most 9). `listEvents()` also takes `'outcome' => 'not_sent'` (skipped and failed together). `$client->automations->eventStory($id, $eventId)` gives one person's whole story: the event, what they wrote, the post, the DM and the conversation after it (`messages`, and `said` for a DM, need the `inbox:read` scope; without it they are `null`).

```php
$results = $client->automations->results($automationId, ['period' => '7d', 'time_zone' => 'Europe/Amsterdam']);
$steps = $results['data']['steps'];
echo "{$steps['commented']} commented, {$steps['got_dm']} got the DM, {$steps['clicked']} tapped the link\n";
foreach ($results['data']['not_sent'] as $row) {
    echo "{$row['count']} not sent: {$row['label']}\n";
}
foreach ($results['data']['series'] as $day) {
    echo "{$day['day']}: {$day['sent']} sent, {$day['clicked']} tapped\n";
}

$story = $client->automations->eventStory($automationId, $tapped['data'][0]['id'])['data'];
echo $story['said'] . "\n";
foreach ($story['messages'] ?? [] as $message) {
    echo "{$message['at']} {$message['direction']}: {$message['text']}\n";
}
```

Follow first (`'follow_gate'` in the actions, Instagram only) sends the link only to people who follow the account. On a comment the private reply is a first message with one button; a tap makes OmniSocials ask Instagram whether the person follows. A follower gets the DM text, anyone else gets the `not_following` message with its button, and every later tap checks again. A DM or a story reply is checked at once. When Instagram gives no answer the link goes out anyway. Texts hold 640 characters and buttons 20; leave them out for the defaults. A person who has not followed yet is an event with outcome `waiting` and `$event['follow_gate']` (`state`, `taps`, `followed`, `checked`, `after_ask`); `stats['followed']` counts the people who followed after the ask. `'enabled' => true` on a Facebook or X automation is a `400 follow_gate_instagram_only`.

```php
$client->automations->update($automationId, [
    'actions' => [
        'dm' => ['text' => 'Here is the guide: https://example.com/guide'],
        'follow_gate' => [
            'enabled' => true,
            'first_message' => ['text' => "Tap the button and I'll send you the link 👇", 'button' => 'Send me the link'],
            'not_following' => ['text' => 'Almost there! Follow @yourbrand first, then tap the button again.', 'button' => 'I follow now'],
        ],
    ],
]);
```

A follow-up (`'follow_up'` in the actions, Instagram and Facebook) sends one more DM `delay_hours` (1 to 23, default 23) after the answer went out, with an optional link `button`. Meta allows an automatic message only within 24 hours after the person's last DM, button tap or quick reply; the comment and the private reply do not open that window. So on an Instagram comment with Follow first off the first DM becomes a tap step, a short text with one button (`tap`, default "Tap the button and I'll send you the link 👇" / "Send me the link"), and the tap sends the DM text. Until the tap the event is `waiting` with `$event['follow_gate']['mode']` `tap`; people who never tap get no link and no follow-up. With Follow first on, its own tap is the tap; DM and story reply triggers need none. A Facebook comment answer has no button, so only people who answer the DM in Messenger get the follow-up. At send time it is skipped when the automation is off, the person said stop, your team answered by hand or the window closed: `$event['follow_up']` carries `state`, `due_at`, `sent_at` and `reason` / `reason_label`, and `stats['follow_ups_sent']` / `stats['follow_ups_skipped']` count them. `null`, `false` or `['enabled' => false]` turns it off and keeps the texts; on `update` it merges (`'button' => null` removes the button). `'enabled' => true` on an X automation is a `400 follow_up_not_supported`.

```php
$client->automations->update($automationId, [
    'actions' => [
        'dm' => ['text' => 'Here is the guide: https://example.com/guide'],
        'follow_up' => [
            'enabled' => true,
            'text' => 'Did the guide help? Book a free call if you want a hand.',
            'delay_hours' => 23,
            'button' => ['title' => 'Book a call', 'url' => 'https://example.com/call'],
        ],
    ],
]);
```

A Facebook Page works the same way, and the DM lands in Messenger: pass `'platform' => 'facebook'` to `$client->automations->create()`, or `'facebook_post_id' => ...` for a Page post published outside OmniSocials. On a post, `'comment_dm_automation' => ['platforms' => ['instagram', 'facebook'], ...]` makes one automation per channel with the same keywords and DM. Facebook has no story replies.

On X, pass `'platform' => 'x'` with `'trigger' => ['kinds' => ['dm'], 'keywords' => ['guide']]`: the X account answers a keyword in a DM, once per person, and every answer ends with "Reply STOP to stop automatic messages." An active X automation needs X DMs on for the workspace (`409 x_dms_off`; `'status' => 'paused'` always saves). An answer over the send cap waits in a queue (`queued`) for up to an hour.

### Publish immediately

```php
$client->posts->createAndPublish([
    'content' => 'Going live right now',
    'channels' => ['x', 'bluesky'],
]);
```

### Per-media alt text

Every `media_urls` / `media_ids` entry accepts either a plain string or an array with an `alt` accessibility description (max 1500 chars). Alt text is delivered to Mastodon (media description), Bluesky (embed alt), X (photos and GIFs), Pinterest (pin alt text), Instagram (images), and LinkedIn (images). Strings and arrays can be mixed, and the same shape works in per-platform maps and `thread_parts` media.

```php
$client->posts->create([
    'content' => 'Sunrise over the harbor',
    'channels' => ['mastodon', 'bluesky'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
    'media_urls' => [
        [
            'url' => 'https://example.com/harbor.jpg',
            'alt' => 'A small sailboat crossing a calm harbor at sunrise, sky in deep orange',
        ],
    ],
]);
```

### Post with platform-specific options

```php
$client->posts->create([
    'content' => 'Behind the scenes of our summer shoot',
    'channels' => ['instagram', 'youtube', 'x'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
    'media_urls' => ['https://example.com/bts.mp4'],
    'instagram' => ['share_to_feed' => true],
    'youtube' => ['title' => 'Summer shoot BTS', 'privacy' => 'public'],
    'x' => ['reply_settings' => 'following', 'made_with_ai' => false],
    // A poll on X (the text is the question); also threads.poll and mastodon.poll:
    // 'x' => ['poll' => ['options' => ['Polls', 'Reports'], 'duration_minutes' => 1440]],
]);
```

### Telegram channels and groups

`telegram` is a channel or group the workspace connected in OmniSocials; the OmniSocials bot posts to it. The `telegram` options: `silent`, `link_preview`, `pin`, `protect_content`, `spoiler` and `caption_above_media` (booleans), up to 3 `buttons` (`{ text, url }`, not on an album or a poll), a native `poll` (2 to 12 options of up to 100 characters, `open_period` 5 to 2628000 seconds, `multiple`; the post text is the question, max 300 characters, no media) and `first_comment` (a reply under the post). Text up to 4,096 characters; with media, text over 1,024 characters is sent as a reply under the media. Albums hold up to 10 photos and videos, files up to 50 MB, no Stories. Once sent, the post's `telegram.result` carries the message ids and the link. Telegram gives bots no view counts: analytics carry the reactions and the poll votes.

```php
$client->posts->create([
    'content' => 'The new collection is live. Tap the button to shop.',
    'channels' => ['telegram'],
    'scheduled_at' => '2026-11-02T09:00:00Z',
    'media_urls' => ['https://example.com/collection.jpg'],
    'telegram' => [
        'silent' => true,
        'pin' => true,
        'buttons' => [['text' => 'Shop now', 'url' => 'https://example.com/shop']],
        'first_comment' => 'Questions? Reply to this message.',
    ],
]);

// A native poll: the text is the question.
$client->posts->create([
    'content' => 'Which day suits the live Q&A?',
    'channels' => ['telegram'],
    'telegram' => ['poll' => ['options' => ['Tuesday', 'Thursday', 'Saturday'], 'open_period' => 86400]],
]);
```

### Discord channels

`discord` is one Discord channel the workspace connected in OmniSocials; the post goes out through the channel's incoming webhook and shows the webhook's name and picture. The `discord` options: `silent`, `link_preview` (default on), `allow_mentions` (default off, so @everyone, @here, role and user mentions show as text and ping nobody) and `spoiler` (booleans), `thread_name` (the post title in a forum or media channel, 1 to 100 characters), up to 5 `buttons` (`{ text, url }`, one row, not with a poll) and a native `poll` (2 to 10 options of up to 55 characters, `duration_hours` 1 to 768, default 24, `multiple`; the post text is the question, max 300 characters, no media). Text up to 2,000 characters. Up to 10 images, GIFs and videos per message; a video or GIF over Discord's 20 MB attachment limit is sent as a link in the text. No Stories. Once sent, the post's `discord.result` carries the message id and the link. Discord gives webhooks no view counts: analytics carry the reactions and the poll votes.

```php
$client->posts->create([
    'content' => 'Patch 2.4 is out. Read the notes below.',
    'channels' => ['discord'],
    'scheduled_at' => '2026-11-02T09:00:00Z',
    'media_urls' => ['https://example.com/patch-notes.png'],
    'discord' => [
        'silent' => true,
        'buttons' => [['text' => 'Patch notes', 'url' => 'https://example.com/patch-2-4']],
    ],
]);

// A native poll: the text is the question.
$client->posts->create([
    'content' => 'Which mode do we test next?',
    'channels' => ['discord'],
    'discord' => ['poll' => ['options' => ['Ranked', 'Co-op', 'Arena'], 'duration_hours' => 48]],
]);
```

### Chained threads (X, Bluesky, Mastodon, Threads)

Provide 2 to 25 `thread_parts` to publish a chained thread instead of a single tweet. Each part is capped at 280 characters (25,000 for X Premium/Premium+ accounts) and can carry its own media (`media_ids` / `media_urls`). The same `thread_parts` shape works for `bluesky` (300 chars per part), `mastodon` (500 chars per part) and `threads` (Meta Threads: 2 to 25 parts, 500 characters per part, up to 10 media per part; parts after the first publish as replies to the previous part, and the Threads caption is taken from part 1).

```php
$client->posts->create([
    'content' => 'How we grew to 10k followers in 90 days',
    'channels' => ['x'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
    'x' => [
        'thread_parts' => [
            ['text' => 'How we grew to 10k followers in 90 days. A thread:'],
            ['text' => '1. We posted every single day, even when it felt pointless.'],
            ['text' => '2. We replied to every comment within an hour.'],
            ['text' => '3. Full breakdown on our blog. Link in bio.'],
        ],
    ],
]);
```

```php
// Meta Threads chain with a carousel on the first part
$client->posts->create([
    'content' => 'Behind the scenes of our summer shoot',
    'channels' => ['threads'],
    'threads' => [
        'thread_parts' => [
            ['text' => 'Behind the scenes of our summer shoot. A few highlights:', 'media_urls' => ['https://example.com/shoot-1.jpg', 'https://example.com/shoot-2.jpg']],
            ['text' => 'Day one: scouting locations at sunrise.'],
            ['text' => 'Day two: the full crew, 14 hours, zero regrets.'],
        ],
    ],
]);
```

On update, pass `'thread_parts' => null` to clear thread mode (revert to a single post); leave the key out to keep the existing thread untouched. The same applies to `bluesky`, `mastodon` and `threads`.

Threads posts can also carry a location tag: pass `'threads' => ['location_id' => '...']` with an id from `$client->locations->search($q, ['platform' => 'threads'])` (see Locations below). On a multi-post thread the tag is applied to part 1, and on update `'location_id' => null` clears it. Threads location tagging is currently rolling out; until Meta approves the permissions it is disabled on production and calls return a clear error.

Threads posts can carry a topic too: pass `'threads' => ['topic_tag' => 'Build in public']`. Unlike a #tag in the text, a topic can hold spaces. 1 to 50 characters, no period and no ampersand; a leading `#` is dropped. On a multi-post thread the topic is applied to part 1, and on update `'topic_tag' => null` removes it.

### X link posts use credits

X bills API posts whose text contains a URL at a premium, and OmniSocials passes that fee through as prepaid credits (20 credits per URL-containing tweet; threads billed per part with a link). When a create targets X and the text contains a URL, the response includes a top-level `warnings` array (a sibling of `data`):

```php
$res = $client->posts->create([
    'content' => 'Read the full story: https://example.com/post',
    'channels' => ['x'],
]);
foreach ($res['warnings'] ?? [] as $warning) {
    if ($warning['code'] === 'x_url_post_credits') {
        echo $warning['credits_required'] . ' credits (balance: ' . $warning['credits_balance'] . ')';
    }
}
```

From `enforce_from` (2026-08-14) the balance is checked at publish time, but credits are only deducted after the post successfully publishes (a failed publish is never charged). If the balance can't cover it, only the X target fails (other platforms publish normally); top up in the dashboard under Settings -> Organisation -> Billing -> Credits, then call `posts->retry()`. Posts without links and media on X stay free. X statistics use credits too, at X's price (see [X statistics use credits](#x-statistics-use-credits)). `$client->credits->get()` reads the balance; top-ups are made in the dashboard.

Separately, every scheduled X link post *reserves* its cost up front. `posts->create()`, `posts->update()`, and `posts->publish()` refuse the request with a `402` `ApiException` whose error code is `x_credits_insufficient` when reserving this post's cost would push the company's total reserved credits past its balance:

```php
use OmniSocials\Exception\ApiException;

try {
    $client->posts->create([
        'content' => 'Read the full story: https://example.com/post',
        'channels' => ['x'],
        'scheduled_at' => '2026-08-15T09:00:00Z',
    ]);
} catch (ApiException $e) {
    if ($e->getErrorCode() === 'x_credits_insufficient') {
        $details = $e->getBody()['error']['details'] ?? [];
        echo "Needs {$details['credits_required']} credits, only {$details['credits_balance']} free ({$details['credits_reserved']} already reserved)\n";
    }
}
```

Drafts are never gated (the gate runs when a draft is scheduled or published), and posts publishing before 2026-08-14 are never gated.

### List, get, update, publish, retry, delete

```php
$page = $client->posts->list(['status' => 'scheduled', 'limit' => 50]);
$posts = $page['data'];

$one = $client->posts->get($posts[0]['id']);
$client->posts->update($one['data']['id'], ['scheduled_at' => '2026-08-02T10:00:00Z']);
$client->posts->publish($one['data']['id']); // publish a draft/scheduled post now
$client->posts->retry($one['data']['id']);   // retry only the failed platforms of a failed/warning post
$client->posts->delete($one['data']['id']);  // returns null (204)
```

`retry` re-publishes only the platforms that failed, on the same post; platforms that already succeeded are never posted again. It is asynchronous: a 200 means the retry is queued, so poll `get` for the outcome. Max 3 retries per platform.

These calls throw a 409 `ApiException` and change nothing when the post is not in a state for them:

- `post_publishing`: `update` or `delete` while the post is publishing (status `posting`) or a retry publishes one of its channels. Poll `get` until the status is `published`, `warning` or `failed`. An `update` with only `tags` still works.
- `review_required`: changes were requested on the post (`approval_status` `rejected`), so `publish`, or an `update` that would schedule it, is refused. It needs a new review: create it again with `approval_workflow_id`. Saving it as a draft works.
- `retry_in_progress`: `retry` while another retry of the post runs.
- `media_processing`: a media id in `create`, `createAndPublish` or `update` is still processing. Wait until `$client->media->get($id)` says `ready`, then send the same request again. A file whose processing failed answers `400 invalid_media`: upload it again.

### Approve or reject a post

```php
use OmniSocials\Exception\ApiException;

// Read the step you review first, then name it on the decision.
$review = $client->posts->getApproval($id)['data'];
$step = $review['current_step'];

try {
    $client->posts->approve($id, stepOrder: $step); // approve the step you reviewed
    // or: reject and stop the workflow (comment optional, or omit / pass null)
    // $client->posts->reject($id, 'Wrong CTA link, please fix.', stepOrder: $step);
} catch (ApiException $e) {
    if ($e->getErrorCode() !== 'step_changed') {
        throw $e;
    }
    // Somebody decided since you read it: nothing was decided. Read the approval again.
    echo 'The review is on step ', $e->getBody()['error']['current_step_order'], "\n";
}
```

Only works on a post with `approval_status: "pending"` (`status: "in_approval"`). Both act on behalf of the user who owns the API key, who must be a listed approver for the workflow's CURRENT step. Steps approve in order, so being an approver on a later step is not enough yet (throws a `PermissionDeniedException` with error code `forbidden`). Approving the last step finalizes the post (`scheduled` or `posting`); rejecting stops the whole workflow immediately, not just the current step.

`$stepOrder` is optional: the `current_step` of `getApproval`. When the review is on another step now (somebody decided since you read it, or a retried call already went through), nothing is decided and the call throws a 409 `ApiException` with code `step_changed` and `error.current_step_order`, the step the review is on now. Without it the call acts on whatever step is current, so a retry after a timeout could approve the next step too. `approve($id)` and `reject($id, $comment)` still work.

### Read the approval review

```php
$review = $client->posts->getApproval($id)['data'];
if ($review['status'] === 'rejected' && $review['rejection'] !== null) {
    echo "Rejected by {$review['rejection']['by']['name']}: {$review['rejection']['reason']}\n";
}
foreach ($review['steps'] as $step) {
    echo "{$step['order']} {$step['name']} {$step['status']}\n";
}
```

`getApproval` returns the review of a post that went through an approval workflow: `status` (`none`, `pending`, `approved`, `rejected`), the `workflow`, who requested it and when, `current_step` (the step the post waits on, null when the review ended), every step with its approvers and their decisions, the `rejection` (`by`, `reason`, `at`, `step`; null when nobody rejected) and the `comments` thread, oldest first. A post without an approval workflow returns `status: "none"` with empty `steps` and `comments`. Read-only; needs the `posts:read` scope.

### Recent platform posts

Fetch recent posts live from the connected platform APIs, including content published outside OmniSocials. Useful for brand-new workspaces where `list()` is empty. Requires the `analytics:read` scope. Each record includes `duration_seconds` (integer, nullable): the video length in whole seconds where the platform reports it — currently TikTok and YouTube; `null` for images and for platforms that don't expose it.

```php
$recent = $client->posts->recentPlatform(['limit' => 10, 'platforms' => ['instagram', 'x']]);
```

## Media

### Upload from a URL (recommended, up to 1GB)

```php
$upload = $client->media->uploadFromUrl([
    'url' => 'https://example.com/launch-video.mp4',
    'name' => 'launch-video-v2',
    'folder' => 'Campaigns',
]);
echo $upload['data']['id'];
print_r($upload['compatibility']);
```

Videos over 100MB are processed in the background and come back with status `"processing"`; when such a file cannot be queued, the call throws a 503 `processing_unavailable` (send the same request again in a minute). Every upload response includes a `compatibility` block listing connected platforms that would reject the file.

### Upload a local file (multipart)

Pass a file on disk as `path`, or the raw file contents as `contents`:

```php
// From a path
$client->media->upload(['path' => './photos/product.jpg', 'name' => 'product-hero']);

// Or from raw bytes (pass a filename so the API can detect the type)
$bytes = file_get_contents('./photos/product.jpg');
$client->media->upload(['contents' => $bytes, 'filename' => 'product.jpg']);
```

`file` still works: a `CURLFile` or `SplFileInfo` in it is a file on disk, a string is raw contents. The SDK never opens a string from `file` as a path, and refuses one that names an existing file (use `path`), so bytes that came from a user can never make it upload a file of your server.

Direct multipart uploads are capped at 100MB by the CDN; use `uploadFromUrl()` or the presigned flow below for bigger files.

### Upload from base64

```php
$client->media->uploadFromBase64([
    'data' => $base64String, // no data URI prefix
    'mime_type' => 'image/png',
    'filename' => 'chart.png',
]);
```

### PDF carousels

Uploading a PDF rasterizes it into one image slide per page (max 20). The response carries `slides` and `media_ids` alongside `data` (the first slide). Pass ALL of `media_ids`, in order, to `posts->create()` to post the deck as a carousel (on LinkedIn a native swipeable document made from the original PDF file, which is kept so text and links stay intact; an image carousel elsewhere). To keep the PDF as ONE library item instead of one item per page, pass `pdf_mode` = `"document"`: the response then has a single `data` item of type `document` (its page images in `pdf.pages`) and `media_ids` holds that one id, which expands into every page at post time.

```php
$pdf = $client->media->uploadFromUrl(['url' => 'https://example.com/deck.pdf']);
$client->posts->create([
    'content' => 'Our Q3 strategy deck',
    'channels' => ['linkedin'],
    'media_ids' => $pdf['media_ids'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
]);
```

### Presigned uploads for large files (up to 1GB)

`createUploadUrl()` mints a one-time upload URL. POST the file to it as multipart form data (field name `file`) within `expires_in_seconds` (600s); the second request needs no auth headers because the single-use token is in the URL. The response of that second request is the created media item (or `media_ids` for a PDF).

```php
$presigned = $client->media->createUploadUrl();

$ch = curl_init($presigned['upload_url']);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POSTFIELDS => ['file' => new CURLFile('./big-video.mp4')],
]);
$uploaded = json_decode(curl_exec($ch), true);
curl_close($ch);
echo $uploaded['data']['id'];
```

### Preflight compatibility check

Check a file against the workspace's connected platforms before uploading. Provide one of `url`, `media_id`, or `size_bytes` + `mime`.

```php
$client->media->check(['url' => 'https://example.com/huge.mov']);
$client->media->check(['size_bytes' => 300000000, 'mime' => 'video/quicktime']);
```

### List, get, rename, move, delete

```php
$items = $client->media->list(['search' => 'hero', 'limit' => 20]);
$first = $items['data'][0];

$client->media->update($first['id'], ['name' => 'hero-v2', 'folder_id' => '12']);
$client->media->get($first['id']);
$client->media->delete($first['id']); // 409 media_in_use if attached to a scheduled post
```

## Folders

```php
$folders = $client->folders->list(); // flat; build the tree via parent_id
$folder = $client->folders->create(['name' => 'Campaigns']);
$client->folders->update($folder['data']['id'], ['name' => 'Campaigns 2026']);
$client->folders->delete($folder['data']['id']); // files move to root, subfolders move up
```

## Hashtag Sets

Save reusable hashtag groups and apply them to posts at create time. Uses the `posts:read` / `posts:write` scopes.

```php
$set = $client->hashtagSets->create([
    'name' => 'Launch',
    'hashtags' => ['saas', 'buildinpublic', 'startup'], // or one string: '#saas #buildinpublic #startup'
]);
echo $set['data']['preview']; // "#saas #buildinpublic #startup"

$client->hashtagSets->list();
$client->hashtagSets->get($set['data']['id']);
$client->hashtagSets->update($set['data']['id'], ['hashtags' => ['saas', 'founder']]); // replaces the full list
$client->hashtagSets->delete($set['data']['id']); // returns null (204)
```

Apply a set when creating a post with `hashtag_set` (the set name, case-insensitive) or `hashtag_set_id`. The set is applied once at create time and tags already in the caption are skipped. `hashtag_placement` is `'caption_append'` (default) or `'first_comment'`, and `hashtag_platforms` restricts the hashtags to a subset of the post's channels. Instagram's 30-hashtag cap returns error code `hashtag_limit_exceeded`.

```php
$client->posts->create([
    'content' => 'Launch day!',
    'channels' => ['instagram', 'x'],
    'scheduled_at' => '2026-08-01T09:00:00Z',
    'hashtag_set' => 'Launch',
    'hashtag_placement' => 'first_comment',
    'hashtag_platforms' => ['instagram'],
]);
```

## Post tags

Tags are your workspace's own labels for posts (a hook style, a format), to filter and compare posts in Analytics. They never go to a platform. Uses the `posts:read` / `posts:write` scopes; the comparison uses `analytics:read`.

```php
$tag = $client->tags->create(['name' => 'Question', 'color' => 'blue']); // color optional
$tagId = $tag['data']['id'];

$client->tags->list();
$client->tags->update($tagId, ['name' => 'Question hook']); // name and/or color
$client->tags->delete($tagId); // ['data' => ['tag' => ..., 'posts_untagged' => 3]], the posts stay

// Tag up to 500 posts at once, published ones included. Items are tag ids or names;
// a new name in add or set becomes a tag. set replaces a post's tags.
$applied = $client->tags->apply([
    'post_ids' => ['1024', '1025'],
    'add' => ['Question'],
    'remove' => [$tagId],
]);
print_r($applied['data']['not_found']); // ids that are not posts of this workspace

// Set tags on a post (ids or names, at most 20). On update, null or [] removes them.
$client->posts->create([
    'content' => 'Would you post this?',
    'channels' => ['tiktok'],
    'tags' => ['Question', 'Talking head'],
]);
$client->posts->update($postId, ['tags' => ['Question']]); // works on published posts too

// Filter by tag (an id or name, comma separated = any of them)
$client->posts->list(['tag' => 'Question']);
$client->analytics->overview(['period' => '30d', 'tag' => 'Question']);

// How each tag did against your normal (default: the last 90 days)
$compare = $client->analytics->tags(['platform' => 'tiktok', 'min_posts' => 5]);
foreach ($compare['data']['tags'] as $row) {
    echo $row['tag']['name'] . ': ' . $row['vs_normal'] . "\n"; // 0.38 = 38% above normal
}
```

Each post carries `tags` (the tag objects) and `trial_reel` (`['strategy' => 'MANUAL' | 'SS_PERFORMANCE']` for an Instagram Trial Reel, else `null`); `analytics->posts($ids)` items carry both too. Error codes: `tag_not_found` (404), `tag_exists` (409, the existing tag is in `error.tag` of `getBody()`), `tag_limit_reached` (409, at most 200 tags per workspace), `invalid_tag_name`, `invalid_tag_color`, `invalid_tags`, `invalid_post_ids`, `too_many_posts`, `too_many_tags` (400).

## Accounts

```php
$accounts = $client->accounts->list();
foreach ($accounts['data'] as $account) {
    echo "{$account['platform']} {$account['username']} {$account['status']}\n";
    if (!empty($account['needs_reconnect'])) {
        echo "{$account['platform']} needs a reconnect: {$account['reauth_reason']}\n";
    }
}
$ig = $client->accounts->get($accounts['data'][0]['id']);
```

`status` is `active` or `needs_reconnect` (the token was revoked or expired; Bluesky also when its sign-in could not be renewed). Posts to a `needs_reconnect` account fail until it is reconnected in the OmniSocials app. OmniSocials Connect customer workspaces can also show `pick_pending` (Facebook, Connect customers only: no Page chosen yet).

An X account also carries `x_statistics` (`posts`, `followers`, `post_schedule`, `source`, `billing`, `state`, `paused_reason`): how often OmniSocials reads its X statistics and who pays. `$client->accounts->update($id, ['x_statistics' => [...]])` changes it; see [X statistics use credits](#x-statistics-use-credits).

## Analytics

```php
// One post: every metric per platform, and the numbers of the post page
$stats = $client->analytics->post('post_id');
print_r($stats['data']['platforms']['instagram']['metrics'] ?? null);
echo $stats['data']['totals']['views'] . ' views after ' . $stats['data']['checks'] . " checks\n";
foreach ($stats['data']['series'] as $check) {
    echo $check['checked_at'] . ' ' . $check['views'] . ' ' . $check['likes'] . "\n";
}

// Batch: up to 100 posts in one call
$batch = $client->analytics->posts(['id1', 'id2', 'id3']);

// The numbers of the Analytics page: last 30 days with today, in your time zone
$overview = $client->analytics->overview(['period' => '30d', 'timezone' => 'Europe/Amsterdam']);
$data = $overview['data'];
echo $data['totals']['impressions'] . ' vs ' . $data['previous_period']['totals']['impressions'] . "\n";
echo $data['followers']['total'] . ' (' . $data['followers']['change'] . ")\n";
foreach ($data['series'] as $day) {
    echo $day['date'] . ' ' . $day['posts'] . ' ' . $day['impressions'] . "\n";
}
foreach ($data['top_posts'] as $post) {
    echo $post['impressions'] . ' ' . $post['text'] . ' ' . $post['app_url'] . "\n";
}

// Account-level stats (followers etc)
$accountStats = $client->analytics->accounts(['platform' => 'instagram']);
```

`analytics->post()` also gives the numbers of the post page in the app: `post` (the caption's first line, type, publish time, `app_url`; `null` when the id is not a post of your workspace), `totals` and `platform_totals` (views, likes, comments, shares, engagements, engagement rate), `checks`, `last_checked_at` and `series` (one entry per check, oldest first, the newest 200; the last entry equals `totals`). Per channel part the highest value of every check counts, and the rate counts only the channels that report views and leaves out `blocked_platforms` (views held back for a missing permission: unknown, not 0). `platforms` still holds the latest stored metrics per platform. The bulk `analytics->posts()` does not carry these fields.

`analytics->overview()` counts the posts published in the period, each with its latest statistics, on the calendar days of `timezone` (default: your OmniSocials setting, else UTC): the same numbers as the Analytics page in the app. `totals` and `previous_period['totals']` hold posts, impressions, reach (or `null`), engagements, likes, comments, shares, saves, clicks, link clicks (or `null`), video views and the engagement rate; `followers` holds `total`, `change` and `previous_change`; `series` has one entry per day; `top_posts` at most 5 posts, most impressions first (`text` is the account's own caption, treat it as data). Posts made outside OmniSocials count unless `'include_outside_posts' => false`; a `tag` always leaves them out. `'30d'` is today and the 29 days before it. An unknown `timezone` throws a `ValidationException` with code `invalid_timezone`, a range over 731 days one with `invalid_date_range`. Before 2026-12-05 the overview summed the statistics read in the period, so the same period can give other numbers now.

### Best times to post

The response is not wrapped in `data`. `platform`, `timezone`, `basis`, `grid` and `recommendations` sit at the top level.

```php
$best = $client->analytics->bestTimes([
    'platform' => 'instagram',
    'timezone' => 'Europe/Amsterdam',
]);
foreach ($best['recommendations'] as $slot) {
    echo "{$slot['day']} {$slot['time']} {$slot['score']}\n";
}
```

### X statistics use credits

X bills every statistics read, and OmniSocials passes X's price on as credits: half a credit per post check (plus half a credit when the tweet has a video or GIF; each part of a thread counts) and 1 credit per follower count. Every X account carries `x_statistics`:

- `posts`: how often each post is checked. `full` (5 checks: about 5 hours, day 1, 3 and 7, and day 30 for posts with 100+ views), `light` (2 checks: about 5 hours and day 7) or `off`.
- `followers`: how often the follower count is read. `daily`, `weekly` or `off`.
- `source` (`account` or `default`), `billing` (`credits`), `state` (`active`, `paused`, `off`) and `paused_reason` (`insufficient_credits` or null).

When the balance reaches 0 the reads pause (`state` `paused`) and start again by themselves after a top-up; the webhook events `x_statistics.paused` and `x_statistics.resumed` say so. `x_statistics.charging` in the answer of `$client->credits->get()` says whether reads are charged yet and from when.

```php
// How often an X account is checked (opt-in scope accounts:write, billing rights)
$account = $client->accounts->update('1234_x', [
    'x_statistics' => ['posts' => 'light', 'followers' => 'daily'], // one key or both
]);
echo $account['data']['x_statistics']['state'], "\n";

// "Update now": read one post's X numbers now (scope analytics:read)
$fresh = $client->analytics->refreshPost(9123);
echo $fresh['data']['credits_used'], "\n";

// The balance and what X statistics cost (opt-in scope credits:read, billing rights)
$credits = $client->credits->get()['data'];
echo $credits['balance'], ' ', $credits['x_statistics']['total_credits_month'], "\n";
```

`analytics->refreshPost` costs nothing when the post was already read that day (UTC) and works at most 5 times a post and 100 times an organisation a day. Errors: `402 insufficient_credits`, `409 refresh_not_available` (no published X tweet), `429 refresh_limit`, `502 refresh_failed` (nothing charged). Because it can cost credits, the SDK retries it only after a 429, never after a 5xx or a timeout. `accounts->update` needs the opt-in scope `accounts:write` and billing rights (manage_billing) for the key's creator, sends only the keys you give, and answers `400 validation_error`, `invalid_value` or `not_supported` (not an X account) and `403 insufficient_permission` (no billing rights for the key's creator). `credits->get` needs the opt-in scope `credits:read` and billing rights.

## Locations (Instagram and Threads place tagging)

```php
$results = $client->locations->search('Griffith Observatory');
$place = $results['data'][0];

$check = $client->locations->validate($place['id']);
if (!empty($check['valid'])) {
    $client->posts->create([
        'content' => 'Golden hour at the observatory',
        'channels' => ['instagram'],
        'media_urls' => ['https://example.com/observatory.jpg'],
        'location_id' => $place['id'],
        'scheduled_at' => '2026-08-01T18:30:00Z',
    ]);
}
```

Threads uses its own location ids (a Facebook Place ID is not a Threads location id). Pass `'platform' => 'threads'` and search by keyword, or by `latitude` plus `longitude` instead of a keyword; use a result's `id` as `threads.location_id` on a post:

```php
$results = $client->locations->search('Griffith Observatory', ['platform' => 'threads']);
// or around a point instead of a keyword:
$results = $client->locations->search(null, [
    'platform' => 'threads',
    'latitude' => 34.1184,
    'longitude' => -118.3004,
]);
$threadsLocationId = $results['locations'][0]['id'];

$client->posts->create([
    'content' => 'Golden hour at the observatory',
    'channels' => ['threads'],
    'threads' => ['location_id' => $threadsLocationId],
]);
```

The Threads response is `{ locations: [...] }` (each with nullable `name`, `address`, `city`, `country`, `latitude`, `longitude`) or `{ error: { code, message } }` with `code` one of `not_available`, `threads_not_connected`, `threads_reauth_required` (reconnect Threads), or `platform_error`. Threads location tagging is currently rolling out; until Meta approves the permissions it is disabled on production and calls return a clear error.

## Pinterest product tags

Tag products on a Pin so people can shop the items in the image. `$client->pinterest->listProducts()` returns the product Pins of the connected Pinterest account; pass their `pin_id` values (max 24) as `product_tags` in the `pinterest` options of the post. Only product Pins of your own account can be tagged; products of other merchants cannot. The tags are added right after the Pin is published. A product that Pinterest refuses never fails the post: the outcome is on the post as `pinterest.product_tags_result` (`requested`, `tagged`, `skipped`, `error`).

```php
$result = $client->pinterest->listProducts();

if (isset($result['error'])) {
    // HTTP 200 without `products`: pinterest_not_connected,
    // pinterest_catalog_access_required or platform_error
    error_log($result['error']['code'] . ': ' . $result['error']['message']);
} else {
    $productTags = array_column(array_slice($result['products'], 0, 3), 'pin_id');

    $client->posts->create([
        'content' => 'Our summer picks',
        'channels' => ['pinterest'],
        'media_urls' => ['https://example.com/summer-look.jpg'],
        'scheduled_at' => '2026-08-01T09:00:00Z',
        'pinterest' => [
            'board_id' => '1234567890',
            'title' => 'Summer picks',
            'product_tags' => $productTags,
        ],
    ]);
}
```

Without `source` the list reads the Pinterest catalog (with `price`, `currency`, `availability` and `item_id`) when the connection has catalog access, else the account's own Pins. Catalog access is given one time in the OmniSocials composer: Pinterest options, Add products, Connect catalog. `'source' => 'pins'` scans up to 250 Pins per call, so `products` can be empty while `bookmark` is set; call again with `['bookmark' => $result['bookmark']]`. To check one Pin id or Pin link before you post, call `$client->pinterest->validateProduct('813744226420795884')`. On `posts->update()` the `pinterest` array replaces the stored one, so leave `product_tags` out to remove the tags.

## Social Inbox

DMs, comments, and mentions from Instagram, Facebook, LinkedIn, TikTok (video comments only), YouTube (video comments only), X (DMs), and Threads (comments and mentions on your Threads posts; no DMs) in one place. TikTok and YouTube replies are comments only; TikTok replies are capped at 150 characters. The list endpoints are **cursor-paginated** (`{ next_cursor, has_more, limit }`), unlike the offset-paginated lists elsewhere. The Threads inbox needs a Threads connection with the reply permission (a 401 `reauth_required` on `reply()` or `hide()` means reconnect Threads; an account connected before 2026-09-14 needs this once).

```php
// List conversations (all filters optional)
$conversations = $client->inbox->listConversations([
    'platform' => 'instagram', // instagram | facebook | linkedin | tiktok | youtube | x | threads
    'type' => 'dm',            // dm | comment | mention
    'unread' => true,
    'limit' => 25,             // 1-100
]);

foreach ($conversations['data'] as $conversation) {
    // Full message history for one conversation.
    // LinkedIn ids contain ":" and "()" - they are URL-encoded for you.
    $messages = $client->inbox->getMessages($conversation['conversation_id']);

    // Mark the whole conversation as read.
    $client->inbox->markRead($conversation['conversation_id']);

    // Reply (text required; attachment optional).
    $client->inbox->reply($conversation['conversation_id'], [
        'text' => 'Thanks for reaching out!',
        'attachment_url' => 'https://example.com/reply.jpg',
        'attachment_type' => 'image', // image | video | audio | file
    ]);

    // Hide or unhide a comment someone left on one of your posts (Facebook,
    // Instagram, TikTok, YouTube, Threads; the message keeps its place).
    $client->inbox->hide($messages['data'][0]['id']);                    // hide
    $client->inbox->hide($messages['data'][0]['id'], ['hide' => false]); // unhide

    // Like or unlike a comment as the Page or account (Facebook, LinkedIn
    // Page, TikTok). The returned message carries its `liked` flag.
    $liked = $client->inbox->like($messages['data'][0]['id']);           // like
    $client->inbox->like($messages['data'][0]['id'], ['like' => false]); // unlike

    // Delete a comment outright, or one of your own replies (Facebook,
    // Instagram, TikTok; YouTube: hide instead). Replies under it go with it
    // (returned as removed_reply_ids).
    $client->inbox->deleteMessage($messages['data'][0]['id']);
}

// Page through with the cursor.
$cursor = $conversations['pagination']['next_cursor'] ?? null;
while ($cursor !== null) {
    $page = $client->inbox->listConversations(['cursor' => $cursor]);
    // ... handle $page['data'] ...
    $cursor = ($page['pagination']['has_more'] ?? false)
        ? $page['pagination']['next_cursor']
        : null;
}
```

### Work queue: what needs an answer

`next()` hands out the next conversation that still needs a reply (the customer's latest DM with no reply after it, or an unreplied comment/mention that is not hidden), with the whole thread and the post it belongs to (`post.url`, `post.media_type`), so a reply can be drafted from one call. DMs that can still be answered come first, then Instagram/Facebook DMs whose 24-hour window has closed (`reply_window.open` is false: answer those from the native app or mark them read), then comments and mentions, oldest first. Replies typed in the native apps count as answers. Only unread items are served by default, so `markRead()` is the durable way to skip one; `exclude` skips conversation ids for the current session only. Always pass `'message_id' => $message['id']` to `reply()` on comment threads: every comment on a post shares one conversation, and without it the reply goes under the newest comment on the post. Pass `include_next` => true to `reply()` to get the following item in the same response. `listConversations(['unanswered' => true])` gives the same set as a plain list.

```php
$next = $client->inbox->next(['platform' => 'instagram']);
while ($next['data'] !== null) {
    $message = $next['data']['message'];
    echo "{$next['remaining']} left. {$message['sender']['username']}: {$message['text']}\n";

    if (!$next['data']['reply_window']['open']) {
        // An Instagram/Facebook DM past Meta's 24-hour window: reply() would
        // throw 422 outside_messaging_window. Answer it in the app, or skip it.
        $client->inbox->markRead($message['conversation_id']);
        $next = $client->inbox->next(['platform' => 'instagram']);
        continue;
    }

    $reply = $client->inbox->reply($message['conversation_id'], [
        'text' => 'Thanks! DM sent.',
        'message_id' => $message['id'], // the comment being answered, not the newest one
        'include_next' => true,
    ]);
    $next = ['data' => $reply['next'] ?? null, 'remaining' => $reply['remaining'] ?? 0];
}
```

### Tag the commenter on Facebook

On a Facebook comment, pass `'mention_author' => true` to `reply` and OmniSocials puts the tag `@[<commenter id>]` before your text: the reply starts with the commenter's name as a clickable link, and Facebook notifies them. Do not write the name or `@[id]` yourself. The answer then carries `mention` with `$result['mention']['status']`: `tagged` (clickable tag), `plain_name` (Facebook did not accept the tag; the reply was edited to start with "@Name" as plain text), `failed` (the reply can show the raw `@[id]` text: delete it with `deleteMessage($result['data']['id'])` and send it again without the option) or `unverified` (posted, but not checked). Only comments on the Facebook Page's own posts; any other conversation answers 400 `mention_not_supported` and nothing is sent.

```php
$result = $client->inbox->reply($item['message']['conversation_id'], [
    'text' => 'Thanks, we ship to Belgium too!',
    'message_id' => $item['message']['id'],
    'mention_author' => true, // Facebook comments only; do not write the name yourself
]);
if ($result['mention']['status'] !== 'tagged') {
    echo $result['mention']['message'], "\n";
}
```

### X DM replies use credits

X DM conversations (`platform` = `x`, `type` always `dm`) cost credits to reply to: each `reply()` send debits **2 prepaid credits** (X's send fee, passed through at cost) before sending, auto-refunded if the send fails. Two `402` error codes are specific to `reply()`:

```php
use OmniSocials\Exception\ApiException;

try {
    $client->inbox->reply($conversation['conversation_id'], ['text' => 'Thanks for the DM!']);
} catch (ApiException $e) {
    if ($e->getErrorCode() === 'insufficient_credits') {
        echo "Balance can't cover the 2-credit send, top up in the dashboard\n";
    } elseif ($e->getErrorCode() === 'x_inbox_suspended') {
        echo "This workspace's X inbox is suspended until a top-up\n";
    }
}
```

`insufficient_credits` means the company balance can't cover the 2 credits. `x_inbox_suspended` means the workspace's X inbox auto-suspended after the balance hit zero; a top-up turns it back on by itself, but DMs that arrived while suspended are not recovered. Same balance and top-up flow as "X link posts use credits" above.

## Ads

Boost a published post or create a new ad on Meta, Pinterest, TikTok, LinkedIn, X and Google. Boosts and new ads are drafts: your code writes the draft, and the person who pays sees the amount and starts the ad in OmniSocials from the draft's `review_url`. A key starts and raises spend itself only with the opt-in **Start ads** switch (scope `ads:spend`). Without it `ads->activate()`, `ads->activateMulti()`, `ads->resume()`, `ads->drafts->launch()`, a budget raise or any change of a campaign that reached the network through `ads->update()`, and the parity calls that switch something on or raise a budget answer `403 start_in_app`, and the error message names the page where the person does it. Google (`api_draft_only` on `ads->capabilities()`) always stops at the draft, also with `ads:spend`. `ads->pause()` and `ads->delete()` stay open, except on the networks in `api_stop_in_app` (Google), where a campaign that reached the network also answers `403 start_in_app`. Only a paused campaign resumes (`409 not_paused`). A draft that a person sent to the workspace's client for approval in OmniSocials carries `client_approval` (the client's answer: `waiting`, `approved`, `changes` with their `note`, or `cancelled`); while it waits, the launch answers `409 waiting_for_client`. A client of the organisation reads no leads, lead forms, ad comments or other people's details in Ads (`403 client_personal_data`). The calls that start or raise spend repeat the amount (`confirm_budget_amount`) and are not retried after a 5xx or a timeout (only a 429), because the first attempt may have started the ad.

The `ads:read` and `ads:write` scopes are opt-in: create the API key with **Ads** switched on (Settings, API). `ads:spend` is the **Start ads** switch under it, offered only to a person with `manage_ads`. A key without a scope it needs gets `403 insufficient_scope`. Ad accounts are connected and picked in the OmniSocials dashboard. Budgets are in major units (10 = 10 EUR) in the ad account's currency: a draft whose `budget.currency` differs from an attached ad account's currency gets `400 currency_mismatch`, and an ads error may name the field in `$e->getBody()['error']['param']` (here `'budget.currency'`). Ad account and campaign ids come back as strings (`'51'`); the methods take an id as a string or an int.

### Create an ad (a draft the person starts)

```php
$caps = $client->ads->capabilities();
print_r([$caps['data']['create_networks'], $caps['data']['network_states']]);

$draft = $client->ads->drafts->create([
    'name' => 'Autumn sale',
    'objective' => 'traffic',
    'platforms' => ['meta', 'linkedin'],
    'budget' => ['amount' => 10, 'currency' => 'EUR'],
    'schedule' => ['duration_days' => 7],
    'targeting' => ['countries' => ['NL', 'BE'], 'automatic_audience' => true],
    'ads' => [[
        'media' => [['url' => 'https://example.com/sale.jpg', 'type' => 'image', 'width' => 1080, 'height' => 1350]],
        'primary_text' => '30% off everything this week',
        'headline' => 'Autumn sale',
        'cta' => 'shop_now',
        'link' => 'https://example.com/sale',
    ]],
])['data'];

// A draft spends nothing. The person checks it and starts it in OmniSocials:
echo 'Check and start the ad here: ', $draft['review_url'], "\n";
```

A draft needs no ad account; `$client->ads->drafts->attachAccount($groupId, ['platform' => 'meta', 'ad_account_id' => '51'])` sets one, and `campaigns[].readiness` says what still stops a network. With a key that has `ads:spend`, `$client->ads->drafts->launch($draft['group_id'], ['confirm_budget_amount' => 10])` starts the draft after the person agreed to the amount; Google is skipped with code `start_in_app`. Without `ads:spend` the call answers `403 start_in_app`. `$client->ads->drafts->update($groupId, [...])` replaces the whole draft (HTTP PUT), so send every field again. On Meta an ad can carry a second upright 9:16 file for Stories and Reels: `'placement_media' => ['stories_reels' => ['url' => ..., 'type' => ...]]`.

### Ad creatives (made in your brand)

`$client->ads->creatives` makes ads for you: pick one of the ad types (Customer story, Comparison, One number, Offer, How-to and more), give a brief, and OmniSocials makes 3 versions in the workspace's brand (picture, short video or carousel, with the ad text). Each made file is also in the media Library, so a draft can use it.

```php
$types = $client->ads->creatives->types()['data'];
// $types['makes']['testimonial'] says what a make produces, $types['briefs']['testimonial'] is a
// starting brief, $types['blocked']['testimonial'] is null when the type can be made, $types['pricing'] the cost.

$made = $client->ads->creatives->make([
    'ad_type' => 'testimonial',
    'brief' => "Quote: \"We plan a month of posts in one afternoon.\" - Sanne, Studio Noord",
])['data']; // HTTP 202: 3 versions in status "making"

do {
    sleep(5);
    $versions = $client->ads->creatives->list(['batch_id' => $made['batch_id']])['data']['creatives'];
    $making = array_filter($versions, fn ($v) => $v['status'] === 'making');
} while ($making !== []);

foreach ($versions as $v) {
    if ($v['status'] === 'ready') {
        echo $v['media']['url'], ' ', $v['ad_text']['headline'] ?? '', "\n"; // put media.url in an ad of ads->drafts->create()
    }
}
```

A make costs 1 credit per version (3 per make) from the organisation's balance (`402 insufficient_credits` when it is too low; at most 20 makes an hour per workspace, `429 too_many_makes`). A version that fails gives its credit back. `make()` is not retried after a 5xx or a timeout (only a 429): read the batch with `list(['batch_id' => ...])` to see whether it started. Facts are never made up: a name, a quote, a number or a price only comes from your brief, the brand kit or your posts, and a missing one shows as a [placeholder]. `list()` pages with `limit` (up to 60) and `before` (the answer's `next_before`); `get($id)` reads one version and `delete($id)` takes it out of the list (its files stay in the Library). `types()`, `list()` and `get()` need `ads:read`; `make()` and `delete()` need `ads:write` and the `manage_ads` permission.

### Boost a post

```php
$accounts = $client->ads->listAccounts()['data'];
$meta = current(array_filter($accounts, fn ($a) => $a['platform'] === 'meta' && $a['is_selected']));

$boost = $client->ads->boost([
    'post_id' => 12345,
    'ad_account_id' => $meta['id'],
    'budget' => ['type' => 'daily', 'amount' => 5, 'currency' => $meta['account_info']['currency'] ?? 'EUR'],
    'targeting' => ['countries' => ['NL']],
])['data'];

// The boost is a draft: the person starts it in OmniSocials.
echo $boost['status'], "\n"; // "draft"
```

`$client->ads->boostMulti()` makes one draft boost per ad account (up to 10, the same budget each). `$client->ads->suggestions()` lists posts that do better than your median, `$client->ads->overview()` the totals (`totals.spend` is null when the campaigns use more than one currency: read `totals_by_currency`, one row per currency, or `totals_converted` for the spend of every currency in `display_currency` at the ECB rate of each day), and `$client->ads->list()`, `get()`, `pause()` and `delete()` manage campaigns. Keyword ideas through the connected Google Ads account: `$client->ads->researchKeywords(['keywords' => ['running shoes'], 'country' => 'NL'])` and `$client->ads->keywordMetrics(['keywords' => [...]])`.


### The rest of the Ads API

Each group is a property of `$client->ads`. A network without a feature answers `400 not_supported_on_network`; `$client->ads->capabilities()['data']['features']` lists what each network offers.

| Property | What it covers |
|----------|----------------|
| `objects` | the live tree of an ad account (`tree()`), one campaign, ad set or ad (`get()`, `update()`, `setStatus()`, `duplicate()`), the import of campaigns made outside OmniSocials (`importStatus()`, `startImport()`, `listExternal()`, `getExternal()`) |
| `targeting` | `search()`, `browse()`, `reachEstimate()`, `bidSuggestions()` |
| `audiences` | customer lists, lookalikes and company lists: `list()`, `create()`, `get()`, `update()`, `delete()`, `addMembers()`, `removeMembers()`, `addCompanies()` (raw emails and phones are hashed before they leave) |
| `campaignAds` | the ads of a campaign: `list()`, `add()` (created paused), `get()`, `setStatus()`, `review()` |
| `leadForms`, `leads` | lead forms (`list()`, `create()`, `get()`, `update()`, `delete()`, `sendTestLead()`) and their leads (`list()`, `counts()`, `update()`) |
| `conversions` | `destinations()`, `goals()`, `createCustom()`, `sendEvents()` |
| `insights`, `reports` | `query()`, `campaign()`, `ad()`, `timeline()`, `performance()`, `alerts()`; background reports (`list()`, `start()`, `get()`) |
| `rules` | automated rules: `list()`, `create()`, `templates()`, `preview()`, `activity()`, `undo()`, `get()`, `update()`, `delete()`, `previewSaved()`, `runs()` |
| `results` | your own numbers per campaign and day: `list()`, `upload()`, `totals()`, `metrics()`, `putMetric()` |
| `media`, `previews`, `partnership`, `comments` | the network's media library, previews drawn by the network (`create()`, `forAd()`), Meta partnership ads (`listContent()`, `listPermissions()`, `setPermission()`), comments on ads |
| `accounts` | one ad account: `health()`, `finance()`, `updateSettings()`, `listUsers()`, `addUser()`, `removeUser()`, `activity()`, `businesses()`, `dsa()`, `hierarchy()`, `identities()` |
| `reachFrequency`, `studies`, `budgetSchedules` | Meta reach and frequency, A/B tests, planned budget increases |
| `google` | Google reports: `searchTerms()`, `recommendations()`, `keywords()`, `assets()`, `sharedBudgets()`, `bidStrategies()`, `adSchedule()`, `labels()`, `localServicesLeads()` |

On campaigns: `$client->ads->duplicate($id)` (a new draft) and `$client->ads->bulkStatus($ids, 'paused')`.

```php
// Search an interest, then target it on Meta in a draft.
$items = $client->ads->targeting->search(['ad_account_id' => 51, 'type' => 'interest', 'q' => 'yoga'])['data']['items'];
$targeting = [
    'countries' => ['NL'],
    'networks' => ['meta' => ['include' => ['interest' => [['id' => $items[0]['id'], 'name' => $items[0]['name']]]]]],
];

// Pause one ad set made outside OmniSocials (no amount needed to pause).
$client->ads->objects->setStatus(51, 'ad_set', '23851', 'paused');
```

The same money rule holds here: switching anything on (`objects->setStatus()`, `campaignAds->setStatus()`, `bulkStatus()` with `active`), adding ads to a running campaign (`campaignAds->add()`), a change of an object on the network (`objects->update()`, `objects->duplicate()`), a rule that can raise spend (`rules->create()` and `rules->update()` with `confirm_max_daily_budget`, `rules->undo()`), a spend cap change (`accounts->updateSettings()`), a reach and frequency reservation (`reachFrequency->reserve()`), a study (`studies->create()`) and a planned budget increase (`budgetSchedules->create()`) need a key with `ads:spend` (else, and on Google always, `403 start_in_app`; a rule: `403 rule_raises_spend`). Each needs the amount from the person's explicit yes, and none of them is retried after a 5xx or a timeout. Rules that notify, pause or lower a budget work with `ads:write`, and at run time a rule never acts on Google. Pausing, deleting and archiving stay open, except on Google.

## Webhooks

Events: `post.scheduled`, `post.published`, `post.failed`, `post.approved` (the last step of a post's approval workflow is approved) and `post.rejected` (an approver rejects the post; it will not publish). The two approval events carry `data.approval` with `status`, `decided_by` (the approver's user id) and `reason` (null on `post.approved`), and an empty `data.targets`. `ad.status_changed` fires when an ad campaign changes status (for example `pending_review` to `active` or `rejected`); its `data` is the campaign, not a post: `campaign_id`, `workspace_id`, `name`, `platform`, `campaign_type`, `status`, `previous_status`, `external_campaign_id` and `budget`. More ad events: `ad.created`, `ad.updated`, `ad.review`, `ad.delivery_issue`, `campaign.created`, `campaign.updated`, `campaign.budget` (these carry the campaign plus `details`), `lead.received`, `ads.sync_failed`, `ads.sync_recovered`, `ads.initial_sync_completed` and `ad_rule.triggered`. Subscribing to `ad.status_changed` or any other Ads event (`ad.*`, `campaign.*`, `lead.*`, `ads.*`, `ad_rule.*`) needs the `ads:read` scope on the key and `access_ads` for its person (`403 insufficient_scope` / `insufficient_permission`). `x_statistics.paused` and `x_statistics.resumed` fire when the organisation's X statistics stop at 0 credits or start again after a top-up, one delivery per workspace with X; `data` is `{ workspace_id, account_id, reason }` (`reason` is `insufficient_credits` or `credits_added`).

### Manage endpoints

```php
$webhook = $client->webhooks->create([
    'url' => 'https://example.com/omnisocials/webhook',
    'events' => ['post.published', 'post.failed'],
]);
echo $webhook['data']['secret']; // save it, it is only shown once

$client->webhooks->list();
$client->webhooks->get($webhook['data']['id']);
$client->webhooks->update($webhook['data']['id'], ['is_active' => false]);
$rotated = $client->webhooks->rotateSecret($webhook['data']['id']);
echo $rotated['data']['secret']; // the old secret keeps signing for 24 hours
$client->webhooks->delete($webhook['data']['id']);
```

Every webhook carries `workspace_id`. `list` and `get` also return the organisation-wide webhooks of the key's organisation (`workspace_id` null, made in the OmniSocials dashboard; they receive the events of every workspace), and `update`, `delete` and `rotateSecret` work on them too. Webhooks you create through the API belong to the key's workspace. When the person behind a webhook loses access to the organisation or workspace, OmniSocials switches the webhook off: `is_active` is false and `last_failure['error']` says why. `update($id, ['is_active' => true])` switches it on again.

### Verify deliveries (plain PHP endpoint)

Every delivery is signed with your webhook secret. The `X-OmniSocials-Signature` header has the form `t=<unix>,v1=<hex>` where the hex value is an HMAC-SHA256 of `"{timestamp}.{rawBody}"`. Always verify against the RAW request body:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use OmniSocials\Webhooks;
use OmniSocials\Exception\WebhookVerificationException;

$payload = file_get_contents('php://input'); // the raw body, untouched
$signature = $_SERVER['HTTP_X_OMNISOCIALS_SIGNATURE'] ?? '';

try {
    $event = Webhooks::verifySignature(
        $payload,
        $signature,
        getenv('OMNISOCIALS_WEBHOOK_SECRET'),
        300 // tolerance in seconds (default)
    );
} catch (WebhookVerificationException $e) {
    http_response_code(400);
    exit;
}

switch ($event['type']) {
    case 'post.published':
        error_log('Published: ' . $event['data']['post_id']);
        break;
    case 'post.failed':
        error_log('Failed: ' . $event['data']['post_id']);
        break;
    case 'post.rejected':
        error_log('Rejected: ' . $event['data']['post_id'] . ' ' . ($event['data']['approval']['reason'] ?? ''));
        break;
}

http_response_code(200);
```

### Verify deliveries (Laravel route)

Use `$request->getContent()` for the raw body, and exclude the route from CSRF verification (webhooks carry no CSRF token):

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use OmniSocials\Webhooks;
use OmniSocials\Exception\WebhookVerificationException;

Route::post('/omnisocials/webhook', function (Request $request) {
    try {
        $event = Webhooks::verifySignature(
            $request->getContent(),
            $request->header('X-OmniSocials-Signature', ''),
            config('services.omnisocials.webhook_secret')
        );
    } catch (WebhookVerificationException $e) {
        return response()->json(['error' => 'invalid signature'], 400);
    }

    if ($event['type'] === 'post.published') {
        logger()->info('Post published', $event['data']);
    }

    return response()->noContent();
})->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
```

`Webhooks::verifySignature()` uses a constant-time comparison (`hash_equals`), rejects timestamps older than the tolerance (replay protection), throws `WebhookVerificationException` on any failure, and returns the parsed event array on success.

### Rotate the secret without missing deliveries

For 24 hours after `rotateSecret()`, every delivery carries two headers: `X-OmniSocials-Signature`, signed with the new secret, and `X-OmniSocials-Signature-Previous`, signed with the old secret (same format, same timestamp and body). Verify the first with the new secret and, when that fails, the second with the old one:

```php
try {
    $event = Webhooks::verifySignature(
        $payload,
        $_SERVER['HTTP_X_OMNISOCIALS_SIGNATURE'] ?? '',
        getenv('OMNISOCIALS_WEBHOOK_SECRET') // the new secret
    );
} catch (WebhookVerificationException $e) {
    $previous = $_SERVER['HTTP_X_OMNISOCIALS_SIGNATURE_PREVIOUS'] ?? '';
    if ($previous === '') {
        throw $e;
    }
    $event = Webhooks::verifySignature($payload, $previous, getenv('OMNISOCIALS_WEBHOOK_SECRET_OLD')); // the old secret
}
```

Rotating again within the 24 hours replaces the previous secret with the one you just rotated out.

## Limits and feature requests

`$client->limits->list()` lists what OmniSocials cannot do, why (`says`) and what to do instead (`instead`): platform rules, features not built yet, features that work in the OmniSocials app only. Read it before you tell a person that something is not possible. When the person still wants a `requestable` entry, send a feature request with its `limit_id`. The request is stored for the person who owns the key; they see it in OmniSocials (Settings, Request a feature) and get an email when its status changes. Works with every key, no scope needed.

```php
use OmniSocials\Exception\ApiException;

$limits = $client->limits->list(['platform' => 'telegram']); // 'area' => 'posts' | 'inbox' | ...
foreach ($limits['data'] as $limit) {
    echo $limit['id'], ': ', $limit['says'], ' ', $limit['instead'] ?? '', "\n";
}

try {
    $result = $client->featureRequests->create([
        'summary' => 'Post our daily update to the Announcements topic of our Telegram group, not to the whole group.',
        'platform' => 'telegram',
        'limit_id' => 'telegram.forum_topics',
    ]);
    // 'created' (new), 'voted' (added a vote to your organisation's open request)
    // or 'already_requested' (you asked before; data is that request)
    echo $result['outcome'], ' ', $result['data']['id'], ' ', $result['data']['status'], "\n";
} catch (ApiException $e) {
    if ($e->getErrorCode() !== 'not_requestable') {
        throw $e;
    }
    // A platform rule or a choice of OmniSocials: nothing was stored.
    $limit = $e->getBody()['error']['limit'];
    echo $limit['says'], ' ', $limit['instead'] ?? '', "\n";
}

$mine = $client->featureRequests->list(); // newest first, at most 50
$one = $client->featureRequests->get($mine['data'][0]['id']); // status, team_answer, team_replies
```

A limit is `{ id, kind, kind_label, area, platforms, title, says, instead, requestable }`; `kind` is `platform`, `by_design`, `not_built`, `beta`, `dashboard_only` or `needs_setup`, and `requestable` is false for `platform` and `by_design`. `limits->list()` also returns `kinds` (a label per kind). A request carries `status` (`open`, `in_progress`, `completed`, `declined`), `votes_count`, `team_answer` and `team_replies`. `summary` is 10 to 1000 characters (what the person wants to do and why), `title` at most 120 (made from the summary when left out); `area` is one of posts, media, inbox, analytics, automations, accounts, ads, team, other. Errors: `400 invalid_summary` / `invalid_title` / `invalid_platform` / `invalid_area` / `unknown_limit`, `409 not_requestable` (the entry is in `error.limit` of `getBody()`), `429 too_many_requests` (10 an hour per person), and `400 invalid_id` / `404 not_found` on `get`.

## Health

```php
$health = $client->health(); // ['status' => 'ok', 'version' => '1.0.0', 'timestamp' => '...']
```

## Error handling

All exceptions thrown by the SDK extend `OmniSocials\Exception\OmniSocialsException`. Non-2xx API responses throw an `ApiException` subclass exposing `getStatus()`, `getErrorCode()`, `getMessage()`, and the parsed `getBody()`:

| Class | Status | Typical API codes |
|---|---|---|
| `ValidationException` | 400 / 422 | `validation_error`, `platform_not_connected`, `invalid_file_type` |
| `AuthenticationException` | 401 | `unauthorized`, `invalid_api_key` |
| `PermissionDeniedException` | 403 | `forbidden`, `insufficient_scope` |
| `NotFoundException` | 404 | `not_found` |
| `RateLimitException` | 429 | `rate_limit_exceeded` (exposes `getRetryAfter()` seconds) |
| `ServerException` | >= 500 | `internal_error` |
| `ApiConnectionException` | n/a | network failure or timeout |
| `WebhookVerificationException` | n/a | invalid webhook signature |

```php
use OmniSocials\Exception\ApiConnectionException;
use OmniSocials\Exception\ApiException;
use OmniSocials\Exception\RateLimitException;
use OmniSocials\Exception\ValidationException;

try {
    $client->posts->create(['content' => 'Hi', 'channels' => ['instagram']]);
} catch (RateLimitException $e) {
    echo 'Rate limited, retry in ' . $e->getRetryAfter() . "s\n";
} catch (ValidationException $e) {
    echo "Bad request ({$e->getErrorCode()}): {$e->getMessage()}\n";
    print_r($e->getBody());
} catch (ApiConnectionException $e) {
    echo 'Network problem: ' . $e->getMessage() . "\n";
} catch (ApiException $e) {
    echo "API error {$e->getStatus()} ({$e->getErrorCode()}): {$e->getMessage()}\n";
}
```

## API scopes

Each API key carries scopes: `posts:read`, `posts:write`, `media:write`, `accounts:read`, `analytics:read`, `webhooks:manage`, plus the opt-in `automations:read` / `automations:write` for comment-to-DM automations, `ads:read` / `ads:write` for ads, `ads:spend` (the **Start ads** switch) to start ads and raise their spend, `accounts:write` for `accounts->update` and `credits:read` for `credits->get`. A call with a missing scope throws `PermissionDeniedException` with code `insufficient_scope`.

## Documentation

Full API reference and guides: [https://docs.omnisocials.com](https://docs.omnisocials.com)

## License

MIT
