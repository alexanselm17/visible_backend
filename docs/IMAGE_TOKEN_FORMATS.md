# Full-image and attached-image tokens

## Setup

Run `php artisan migrate` and `php artisan optimize:clear` after deploying this change.

In **Admin → Tokens → Pricing & reach rules**, configure **Emerald · Attached image** and enable **Available for purchase & new submissions**. Its price is deliberately unset and the type starts disabled: no selling price has been invented. The existing Platinum ID, unit price, wallets, reserved balances, purchases and previous submissions are preserved. The migration only gives the default “Platinum” name a clearer label and adds the new type; rerunning it does not reset configured prices or balances. Rollback preserves financial records.

If the attached-image token was already installed as `PLATINUM_ADS`, the follow-up migration renames that same row to `EMERALD`. Its ID, configured price, activation, reach rules, balances, reservations and purchase/submission history stay unchanged. Default display names become **Emerald · Attached image**; custom names are preserved. Clients must now send `EMERALD` for token quotes/purchases/adjustments; the advert format remains `ADS_IMAGE`. Historical transaction descriptions are not rewritten.

On older MySQL installations with an `ENUM`/`SET` format column, the migration widens `advert_images.type` / `advert_submissions.type` to a 20-character string while retaining values, nullability and the default. Existing string columns are left alone. Back up production and test the migration on a staging copy first.

| Advert format | API submission/usage `type` | Purchase/wallet token code | Delivery |
| --- | --- | --- | --- |
| Full image / standalone poster | `IMAGE` | `PLATINUM` | Personalized full-image download |
| Image advert attached to a member's own image | `ADS_IMAGE` | `EMERALD` | Member image + advert through `/api/v1/image/stamp` |
| Video | `VIDEO` | `GOLD` | Existing video flow |
| Text | `TEXT` | `SILVER` | Existing text flow |

Legacy `image` and the alias `FULL_IMAGE` normalize to `IMAGE` on quote/submission input; `ads` normalizes to `ADS_IMAGE`. Existing published `ads` records are recognized as attached-image adverts without rewriting their history. Existing image submissions remain assigned to their existing Platinum token; no balances are converted or duplicated into the new wallet.

Both image formats currently require **3 submission tokens + ceil(target_reach / people_per_token)**. Each has its own price per token and reach coverage. Video/text submission charges remain 5/1. This change separates service-credit types; it does not switch to a per-advert member reward model. Member earnings remain performance based.

Prices for the two image tokens must differ. Gold must remain above each image price and Silver below each. There is no forced ordering between the two image prices. Those existing price-tier safeguards are validated through the API and Filament, including updates to Gold/Silver or the original Platinum. Pending purchases retain their recorded purchase price. Already submitted adverts retain their token type and captured reach pricing, even if current prices/reach coverage change.

## API / Flutter integration

1. Read `GET /api/v1/tokens/types` and show both image choices by their names/codes. `purchasable` is false until an admin supplies a price and enables the type. Do not hardcode three token types or combine the two image balances.
2. For purchase quotes, purchases or staff wallet adjustments, send `token_type: "PLATINUM"` or `token_type: "EMERALD"` to the existing token endpoints. Wallet responses, transaction history and purchase confirmations remain separated by token type.
3. For `POST /api/v1/tokens/usage-quote` and `POST /api/v1/campaign-owner/campaign/submission`, send `type: "IMAGE"` or `type: "ADS_IMAGE"`. Image submissions require multipart `images[]`, a target reach and the existing brief fields. **Full image (`IMAGE`, including legacy `image` / `FULL_IMAGE`) accepts 1–10 source images; Ads image (`ADS_IMAGE`, including legacy `ads`) still accepts exactly one.** Each source must be JPG/JPEG/PNG/WebP and no larger than 10 MB. Submit repeated `images[]` file parts (or indexed `images[0]`, `images[1]`, etc.), not an `image` field or JSON URLs. The backend selects the wallet from the format; a client cannot override it by sending another token code. Available full-image tokens cannot pay for an attached-image submission, or vice versa.
4. Advert-list responses now include `media_type`, `posting_format`, `token_type`, `requires_personal_image`, `download_url` and `stamp_url`. Use these flags rather than assuming every advert has a standalone download. For attached-image ads, `download_url` is null and `stamp_url` points to `/api/v1/image/stamp`.
5. Full images use `GET /api/v1/image/advert/{advertId}/download` as before. Attached-image ads use authenticated multipart `POST /api/v1/image/stamp` with `advert_id`, the member's `image` and optional `layout`. **Send the bearer token to `/stamp` too.** `identifier` is now optional; it is derived from the signed-in member, and a supplied different identifier is rejected. The generated file contains the same verifiable user/advert-bound ownership proof used by screenshot verification. No visible QR/disclaimer was added.

For multi-image Full image briefs, all originals are stored separately in upload order and returned in `media` / `original_images` with their URLs. The existing designer workflow combines these sources into **one final banner** and uploads it as the single `final_image` (still at most 10 MB); publication and personalized downloads use that finished banner, not separate source adverts. The submission/admin brief shows all sources and the final-upload form explains this requirement. The backend does not automatically stitch the originals or verify that the final artwork includes every source. Token usage remains **3 Platinum submission tokens plus reach tokens for one advert**, independent of source-image count. A failure midway through storing a batch rolls back the campaign/submission/reservation and removes all files already moved. Hosting upload/request limits must accommodate the complete multipart request; application validation does not raise PHP or web-server limits.

Example usage quote:

```json
{
  "type": "ADS_IMAGE",
  "target_reach": 100
}
```

Example token purchase:

```json
{
  "token_type": "EMERALD",
  "quantity": 20
}
```

The standalone download rejects attached-image ads. The stamp endpoint and admin layout studio reject full-image adverts. These checks enforce the supported generation workflow; images distributed to users cannot be made impossible to copy or edit. This is not a claim that a public media URL or screenshot can prove every aspect of the user's final post layout.

## Workflow and admin coverage

- On submission, the signed-in user's oldest campaign is reused unchanged. If they have no campaign, one is created for that same user using the business profile's trimmed business name, or `<full name> campaign` when the profile/name is absent. Names fit the 255-character campaign column, retaining the personal-name suffix. Sending a different `user_id` does not redirect campaign ownership or token charges. Creation is serialized per owner within the submission transaction; a pricing, balance or media-storage failure rolls it back together with the submission/reservation. Existing campaigns are never renamed or reassigned by this fallback. No business profile is created and no new migration is needed.
- When approving an **Ads image** in **Campaigns → Submission workflow**, choose its **Image layout**: Story, Balanced, Advert focus, Smart overlay or Floating advert. The modal starts with Smart overlay; the admin can choose any supported layout before confirming. The choice is saved on `advert_submissions.layout`, shown in the brief/table, and copied to `advert_images.layout` when published and reposted. Full-image/video/text approvals do not use a composition layout. Design upload and token settlement/pricing are unchanged.
- Deploy the nullable layout columns with `php artisan migrate` (migration `2026_11_30_100000_add_layout_to_advert_submissions_and_images.php`). Existing records are not backfilled or given an invented layout; reruns and rollback preserve saved choices. API approval accepts optional `layout` for attached images; omitting it preserves legacy behaviour. Invalid layouts, and layout choices for other formats, return 422. The admin modal requires a supported choice for attached images.
- Listings include `layout` and `layout_locked`. When a saved layout exists, `/image/stamp` always uses it, even if an old client sends a different supported `layout`; its response reports the actual layout, `layout_locked: true` and only that layout in `available_layouts`. The admin layout studio uses the same choice and disables its picker for these adverts. Existing adverts with null layout retain the optional member-selected layout and Story fallback until staff save a layout. Clients should hide/disable their layout picker when `layout_locked` is true.
- **Campaigns → Published adverts → Create/Edit** offers media types in this order: **Text, Full image, Ads image, Video**. Ads images show a required picker with the same five layouts used during approval; a missing legacy choice starts at Smart overlay when editing. Staff can change the layout of direct or owner-funded published Ads images. Saving updates the published advert's layout for future stamping, studio previews and new reposts; it does not rewrite the original submission's approval choice, existing reposts or already-downloaded images, and does not charge tokens again. Other formats hide the layout picker and save no layout. The paid media type of an owner-funded advert stays locked and is validated on the server. Legacy `ads`, `image` and `FULL_IMAGE` values are displayed as the matching canonical media type without duplicate options. Text requires no media upload; image formats require an image, and Video requires a video and thumbnail.
- Submission approval and image design support both formats; both require a final image. Image-token submissions cannot publish a video as their final media.
- Reservations, settlement, extra-token checks and rejection refunds use the captured token wallet, never a combined Platinum balance. A mismatch between a submission and its token type is rejected.
- Paid published adverts keep their funded format. To change formats, submit and fund a new advert. Direct staff adverts can select either format without pretending to be an owner-funded submission.
- Reposts retain the original format and submission association. The existing repost billing behavior is unchanged; no extra image-token charge or automatic conversion was introduced.
- Pricing/reach rules, estimator, purchases, owner wallets, transactions/reservations, submission details/filters, published-advert filters and the layout studio all distinguish the formats. Legacy `ads` records are included in the attached-image filter.
- Original creative/source files are still available in the authorized design/admin workflow. Display/download routing controls are not a DRM or screenshot-layout classifier.

There is no Flutter project in this repository. Update its token picker and format handling to consume the above contract, and ensure the stamp request sends authentication. No Google Play billing declaration or payment-provider integration is changed by this backend token split.

## Validation for this change

- `FullImageSubmissionUploadsTest` covers ordered multi-source uploads, the 10-file limit, aliases, unchanged single-source Ads images, file type/size checks, admin previews and the single-banner design/publication flow, unchanged per-advert token settlement, rejected multiple final images and transactional cleanup when a later source fails. Tests use isolated SQLite/storage and no live account or payment.
- `ApprovedImageLayoutTest` covers all five admin approval choices, validation and access checks, non-attached formats, legacy callers, unchanged wallet settlement, publication/repost propagation, locked stamping, original ownership-watermark verification, listing metadata, studio previews and migration install/rerun/rollback/reapply in an isolated SQLite database. No live database is migrated by these tests.
- Full automated suite: 108 tests, 1,049 assertions passed, including the existing layout pixel/visibility tests, new image-format workflows and Emerald rename preservation/conflict checks.
- Isolated SQLite databases passed console migration install, rollback and reapply checks for both the image-token split and Emerald rename, preserving wallet balances, token IDs, configured prices and purchase records. A repeated migration run also correctly reported nothing to migrate.
- Formatting, PHP syntax checks, compiled views and route registration passed.
- A separate temporary MySQL instance could not complete startup in this environment, so MySQL execution (including the legacy-enum conversion) was not verified here. No live application database was migrated or connected to for these checks.
