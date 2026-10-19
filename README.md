# Nile Supplies CRM

Internal CRM and admin dashboard for Nile Supplies, served at **crm.nilesupplies.com**.

- Next.js 15 (App Router) and TypeScript
- Tailwind CSS v4
- Auth.js (next-auth v5) with credentials, JWT sessions
- Vercel Postgres (Neon), connected through **POSTGRES_URL**
- Vercel Blob for stored files, Resend for automated emails, pdf-lib for proforma invoices

## Access rules

- There is no registration flow and no public sign-up.
- Only **existing, active** rows in **crm_users** can sign in.
- The email must be on the exact domain **@nilesupplies.com** (subdomains and look-alikes are rejected). This is enforced in **lib/access.ts**, in the Auth.js callbacks, and by a CHECK constraint on the table.
- Passwords are stored only as bcrypt hashes.

## Environment variables

| Name | Where it comes from |
| --- | --- |
| POSTGRES_URL | Injected by Vercel when the Postgres database is linked (Storage tab) |
| AUTH_SECRET | Set in Vercel project settings; generate with **npx auth secret** |
| BLOB_READ_WRITE_TOKEN | Injected by Vercel when the Blob store is connected (Storage tab) |
| RESEND_API_KEY | Resend dashboard > API Keys; set in Vercel project settings |
| RESEND_FROM_EMAIL | Optional sender display name; the address is always contact@nilesupplies.com (other addresses are ignored) |
| CRON_SECRET | Long random value; Vercel Cron sends it as a Bearer token |

Never commit real values. See **.env.example**.

## Database

Run **db/schema.sql** once against the linked database (Vercel Storage > the database > Open in Neon > SQL Editor). It creates crm_users, suppliers, buyers, inquiries, orders and activities, and is safe to re-run.

Then run the migrations in **db/migrations** in order. They are additive and safe to re-run:

- **001_admin_invitation_uses.sql** one-time invitation codes
- **002_sop_integration.sql** attachments, quotes, email_dispatches, orders.delivered_at, inquiries.idempotency_key

## Files

Inquiry files, proforma invoices and order documents (Commercial Invoice, Phytosanitary Certificate, Certificate of Origin, Bill of Lading) are stored in Vercel Blob under a random, unguessable name. The Blob URL is kept in the database and never sent to the browser: downloads go through **/api/attachments/[id]**, which requires a signed-in user and serves the original filename. Uploads are limited to 4 MB per file.

## Automations

| Route | Schedule (UTC) | What it does |
| --- | --- | --- |
| /api/cron/weekly-qc | Mondays 08:00 | SOP-03: QC update request to the supplier of every order in PO Issued or In Production, once per order per ISO week |
| /api/cron/post-delivery | Daily 10:00 | SOP-07: condition check to the buyer 48 hours after delivery, once per order |

Both require **Authorization: Bearer CRON_SECRET** and record every email in **email_dispatches** before sending, so a repeated run never sends a duplicate. Without RESEND_API_KEY they answer 503 and send nothing.

## API

- **GET /api/inquiries** (signed in): latest inquiries, optional **status** and **limit**.
- **POST /api/inquiries** (signed in): creates an inquiry. Requires an **Idempotency-Key** header; JSON or multipart with **buyer_company**, **buyer_contact**, **buyer_email**, **category**, **details** and up to 5 **attachments**.

## Adding a staff member

An administrator creates each account. Generate a bcrypt hash locally:

~~~bash
node -e "console.log(require('bcryptjs').hashSync(process.argv[1], 12))" 'CHOOSE-A-STRONG-PASSWORD'
~~~

Then insert the user (the email must end in @nilesupplies.com):

~~~sql
INSERT INTO crm_users (email, name, role, password_hash)
VALUES ('firstname@nilesupplies.com', 'First Last', 'admin', '<bcrypt hash>');
~~~

To revoke access, set **is_active = false**.

## Local development

~~~bash
npm install
vercel env pull .env.local
npm run dev
~~~

## Structure

- **app/login** sign-in page (no sign-up)
- **app/(dashboard)** protected area: overview, inquiries, orders, buyers, suppliers
- **app/(dashboard)/inquiries/[id]** inquiry detail: buyer, items, SLA, attachments, quote form and proforma invoice
- **app/(dashboard)/orders/[id]** order detail: logistics milestones and the document vault
- **app/api/attachments** authenticated upload and download
- **app/api/inquiries** inquiry API
- **app/api/cron** weekly QC and post-delivery emails
- **app/api/auth/[...nextauth]** Auth.js route handlers
- **auth.ts** Auth.js configuration, the requireUser() guard and getUser() for API routes
- **lib/db.ts** Postgres client, **lib/access.ts** domain rule, **lib/files.ts** Blob storage, **lib/email.ts** Resend, **lib/proforma.ts** PDF
- **db/schema.sql** initial CRM schema, **db/migrations** later changes

## Supplier quote → proforma → approval → purchase order

Run `db/migrations/004_supplier_quote_automation.sql` once (additive, safe to re-run).

1. **Supplier quote link** (admin, inquiry page → "Supplier quote link & proforma"): creates a random UUID link
   `/supplier-quote/<token>` tied to the inquiry and supplier, optionally emailed to the supplier. Only the SHA-256 of the
   token is stored; links expire (1–30 days), are single use, and creating a new one revokes the supplier's older unused links.
2. **Supplier submits** Base Price (USD total), Lead Time and Validity (1–90 days). The link is consumed and the quote saved in
   one statement, once per inquiry. Pricing: freight = 10% of base; total = (base + freight) × 1.15.
3. **Proforma invoice**: the PDF is generated, stored, and emailed through Resend to the buyer with a single-use approval link
   `https://nilesupplies.com/approve-quote/<token>` (the website redirects it to the CRM). The inquiry becomes **Quoted** only
   after Resend accepts the email; failures are logged and can be retried from the inquiry page.
4. **Buyer approval** (`/approve-quote/<token>`): the buyer approves and uploads the SWIFT receipt (PDF/JPG/PNG, ≤ 4 MB). In one
   statement the token is consumed, an order is created at **Deposit Received** and the receipt is stored on the order.
5. **Purchase order**: a PO PDF at the supplier's original base price is emailed to the supplier ("Deposit received. Please
   begin processing this order immediately.") and the order moves to **PO Issued**. A failed send keeps Deposit Received and
   can be retried from the order page.

Every email is claimed in `email_dispatches` before sending, so retries never send duplicates.
