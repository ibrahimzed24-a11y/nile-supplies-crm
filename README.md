# Nile Supplies CRM

Internal CRM and admin dashboard for Nile Supplies, served at **crm.nilesupplies.com**.

- Next.js 15 (App Router) and TypeScript
- Tailwind CSS v4
- Auth.js (next-auth v5) with credentials, JWT sessions
- Vercel Postgres (Neon), connected through **POSTGRES_URL**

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

Never commit real values. See **.env.example**.

## Database

Run **db/schema.sql** once against the linked database (Vercel Storage > the database > Open in Neon > SQL Editor). It creates crm_users, suppliers, buyers, inquiries, orders and activities, and is safe to re-run.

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
- **app/api/auth/[...nextauth]** Auth.js route handlers
- **auth.ts** Auth.js configuration and the requireUser() guard
- **lib/db.ts** Postgres client, **lib/access.ts** domain rule
- **db/schema.sql** initial CRM schema
