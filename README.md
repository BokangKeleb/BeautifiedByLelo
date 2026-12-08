# Beautified by Lelo — Website

A PHP and MySQL e-commerce website built for Beautified by Lelo. The application includes a customer storefront and an administration area.

## Main functionality

- Product catalogue, product details, search and category browsing
- Customer registration, login and account management
- Shopping cart and checkout flow
- PayFast payment integration (sandbox configuration by default)
- Optional The Courier Guy / ShipLogic delivery quotations
- Appointments and custom wig requests
- Order tracking, exchanges and customer conversations
- Admin tools for products, categories, stock, orders, appointments, promotions and reports

## Technology

- PHP (PDO and MySQLi)
- MySQL or compatible MariaDB database
- HTML, CSS and JavaScript
- Apache configuration for local development and hosting

## Local setup

1. Set up a local PHP/MySQL environment, such as XAMPP, with Apache, PHP 8+ and the PDO MySQL / MySQLi extensions enabled.
2. Create a MySQL database for the project.
3. Copy `includes/config.local.example.php` to `includes/config.local.php`.
4. Edit `includes/config.local.php` with your local database credentials and the business settings you are authorised to use.
5. Keep PayFast in sandbox mode while testing. Leave ShipLogic disabled until you have a valid API key and have checked the collection and parcel settings.
6. Ensure the `storage/` and `uploads/` directories are writable by the PHP process in your local environment.
7. Configure the application's base database schema before opening the site. `includes/schema.php` applies incremental changes to the existing application tables; it is not a complete blank-database installer.
8. Open the project through your local Apache server.

Do not put private credentials in `includes/config.php`. The real local settings belong in `includes/config.local.php`, which is excluded by `.gitignore` and should never be committed.

## Media and data are intentionally excluded

For privacy and security, this repository does not include runtime logs, customer-submitted exchange photographs, uploaded product/category/gallery images, private configuration, or a production database export. Add only media that the business has permission to publish, and keep customer uploads and live data outside source control.

The logo and interface assets under `images/` are retained. The empty `uploads/` subdirectories and their Apache restrictions are retained so the application has the expected folder structure.

## Before deployment

- Create a private `includes/config.local.php` on the server using the example file as a guide.
- Use unique production database credentials and keep all API keys and SMTP passwords out of Git.
- Configure HTTPS and verify the server's Apache rules.
- Keep uploaded media and runtime logs outside the public repository.
- Back up the live database and files before deploying any application changes.
- Review the commit history for previously committed secrets before making a repository public.

## Licensing

No open-source licence is included. Do not assume that public visibility grants permission to reuse the client's branding, photographs, or application code.
