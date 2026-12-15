# OceanViewFlats

Direct booking platform and guest management system for premium beachfront short-term rental accommodations in Santa Marta, Colombia.

## Language

### Accommodations

**Property**:
A specific physical residential apartment managed by OceanViewFlats and offered for short-term rental. Display names in guest-facing interfaces may be localized to match the target market (e.g., "Apartment", "Apartamento"), but Property remains the canonical domain entity.
_Avoid_: Flat, Apartment, Unit, Condo, Listing

**Assigned Parking Space**:
A private, covered, numbered vehicular bay within Edificio Salguero Sunset deeded and allocated to a specific Property at no extra nightly surcharge. Exact bay numbers are private operational fulfillment data disclosed exclusively post-registration inside the private **Guest Guide** (and authenticated Admin Console) and are never published on public pages, structured data, Destination Guides, or LLM discovery files.
_Avoid_: Parking Spot, Garage, Car Stall, Driveway

### Stay Duration

**Check-in Date**:
The calendar date on which Guests are authorized to occupy the Property.
_Avoid_: Arrival Date, Start Date

**Check-out Date**:
The calendar date by which all Guests must vacate the Property.
_Avoid_: Departure Date, End Date

**Night**:
The atomic unit of duration and pricing for a Reservation, spanning from afternoon arrival on a date to morning departure the following day. Every Reservation requires a minimum duration of one Night.
_Avoid_: Day, Stay Unit

### Pricing & Currency

**Nightly Rate**:
The base monetary charge for a single Night at a specific Property, dynamically resolved from the seasonal pricing calendar.
_Avoid_: Daily Price, Base Fee, Night Cost

**Quote**:
The calculated, authoritative monetary assessment for a specific Reservation, consisting of the itemized aggregation of each Night's Nightly Rate plus the mandatory Cleaning Fee, settling in Settlement Currency (COP).
_Avoid_: Estimate, Bill, Total Price, Cost

**Cleaning Fee**:
A mandatory, flat per-reservation surcharge assessed on every Direct Reservation to cover property preparation and sanitation between Guest stays, established per Property.
_Avoid_: Sanitation Charge, Maid Fee, Turnover Fee

**Building Registration Fee**:
The mandatory statutory fee of 20,000 COP per person assessed by the Edificio Salguero Sunset condominium administration for guest registration and common area amenities access, payable directly at the front-desk reception upon arrival.
_Avoid_: Lobby Register, Resort Fee, Building Fee, Common Area Surcharge, Reception Tax, Porter Fee

**Settlement Currency**:
The authoritative currency for all pricing, quotations, and financial transactions, which is Colombian Pesos (COP). Any foreign currencies presented in interfaces are non-authoritative reference conversions.
_Avoid_: Base Currency, Currency Code, FX

**Seasonal Rate Tier**:
A contiguous calendar date window assigned a customized Nightly Rate and minimum stay requirement for a specific Property, taking precedence over default baseline pricing.
_Avoid_: Price Tier, Custom Rate, Rate Rule, Season Block, Pricing Period

### Reservations

**Reservation**:
A time-bounded contractual commitment securing a specific Property for an agreed date range between a Check-in Date and a Check-out Date.
_Avoid_: Booking, Booking Request, Order, Rental

**Direct Reservation**:
A Reservation originated and transacted directly through OceanViewFlats, maintaining full Guest identification, payment records, and access fulfillment workflows.
_Avoid_: Internal Booking, Native Reservation, Website Booking, Direct Booking

**Manual Reservation**:
A Reservation originated directly by an administrator without an external payment gateway (e.g. phone inquiry, external bank wire, or owner occupancy), attributed to an administrative payment source and confirmed immediately to secure calendar dates. Identified by a unique `res-man-*` Reservation UID, which functions as an authoritative lookup token across both the Guest Registry and Guest Guide. Distinct from statutory *Guest Registration* / *Guest Registry*, which refers solely to Colombian police registration compliance (SIRE/TRA) and building registration fees.
_Avoid_: Offline Booking, Phone Order, Admin Reservation, Walk-in, Manual Registration

**External Reservation**:
A Reservation originating from an external Online Travel Agency (e.g. Airbnb) where financial settlement occurs out-of-band on the external platform, but guest identity, legal Guest Registry completion, and Access Credentials fulfillment are managed within OceanViewFlats. Identified by a unique `res-abnb-*` Reservation UID and linked to an External Confirmation Code and optional Channel Block UID.
_Avoid_: External Booking, OTA Hold, Airbnb Order

**Reservation UID**:
The unique authoritative identifier assigned to every OceanViewFlats Reservation (`ovf_*` for Direct Reservations, `res-man-*` for Manual Reservations, `res-abnb-*` for External Reservations), delivered out-of-band to the Primary Guest and serving as the mandatory lookup token for private Guest Registry and Guest Guide fulfillment. Distinct from an *External Confirmation Code*.
_Avoid_: Reservation Code, Booking Code, Booking ID, Reference Token


**Pending Reservation**:
A temporary hold on a Property's calendar created during checkout that preserves dates while awaiting payment confirmation, expiring automatically after either the Standard Hold Window or Voucher Hold Window depending on the selected Payment Method.
_Avoid_: Unpaid Booking, Temporary Hold, Cart

**Standard Hold Window**:
The configurable duration (base standard of 30 minutes, overridable by environment configuration) during which interactive digital checkouts (Card, PSE) hold calendar dates before expiring.
_Avoid_: Timeout, Lock Duration, TTL

**Voucher Hold Window**:
The extended 72-hour duration during which a Pending Reservation holding an unredeemed Cash Voucher reserves calendar dates before expiring automatically.
_Avoid_: Long Hold, Extended Grace Period, Ticket Expiration

**Confirmed Reservation**:
A Reservation backed by verified payment that definitively locks the Property's calendar for the reserved dates.
_Avoid_: Paid Booking, Finalized Reservation

**Cancelled Reservation**:
A previously held or confirmed Reservation that has been voided, releasing the dates back to general availability.
_Avoid_: Void Booking, Expired Hold

**Concluded Reservation**:
A Confirmed Reservation whose stay duration has completed past 23:59:59 COT on the Check-out Date. Concluded Reservations permanently invalidate and suppress public Guest Guide credentials and Guest Registry access, redacting all personal guest identity and stay details to prevent data information leaks.
_Avoid_: Ended Reservation, Expired Reservation, Finished Booking, Past Booking

**Resurrection Defense**:
The architectural invariant preventing delayed asynchronous payment webhooks, out-of-order gateway notifications, or duplicate submissions from reactivating, confirming, or altering the stay status, dates, or **Access Credentials** of a **Cancelled Reservation** or **Concluded Reservation**, while still permitting authorized post-cancellation financial reconciliation (such as webhook refund synchronization or a **Cancellation Settlement Adjustment**).
_Avoid_: Zombie Prevention, Late Webhook Lock, Status Guard

**Cancellation Dry-Run**:
A side-effect-free simulation and financial calculation of a Reservation's Refundable Balance, elapsed days to Check-in Date, and applicable Policy Retention, evaluated prior to executing a cancellation.
_Avoid_: Refund Preview, Cancellation Estimation, Refund Quote

**Primary Guest**:
The individual who initiates and pays for the Reservation, holds legal and financial responsibility for the stay, and is contractually required to be one of the staying occupants.
_Avoid_: Booker, Lead Guest, Main Guest, Customer, Client

**Guest**:
Any individual authorized to occupy the Property during a confirmed Reservation, including the Primary Guest and accompanying registered companions.
_Avoid_: Occupant, Companion, Visitor, Tenant

**Maximum Occupancy**:
The standard baseline capacity of 6 Guests permitted for a Property on a Reservation without administrative override.
_Avoid_: Guest Cap, Max Headcount, Platform Limit, Property Limit

**Occupancy Override**:
An administrative authorization on a Reservation expanding its permitted Guest capacity beyond the standard Maximum Occupancy, allowing either the Primary Guest via the Guest Registry or an Admin User via the Admin Console to register additional Guests.
_Avoid_: Limit Bypass, Extra Guest Exception, Over-capacity Flag

### Payments & Settlement

**Payment Method**:
The financial transaction rail chosen by the Primary Guest during checkout (Credit/Debit Card, PSE bank transfer, or Cash Voucher).
_Avoid_: Payment Type, Gateway Option, Payment Mode

**Instant Settlement**:
Synchronous payment authorization and capture resulting in immediate transition of a Pending Reservation to Confirmed Reservation.
_Avoid_: Direct Pay, Immediate Capture

**Asynchronous Settlement**:
An out-of-band payment workflow (PSE bank transfer or Cash Voucher) where payment confirmation arrives asynchronously via webhook callback.
_Avoid_: Delayed Payment, Offline Order

**Cash Voucher**:
An offline payment instrument (e.g., Efecty) that generates a physical voucher payable at authorized retail locations within the Voucher Hold Window.
_Avoid_: Ticket, Slip, Cash Receipt

**Idempotency Key**:
A unique client-generated token ensuring a payment transaction is processed exactly once, protecting against double-charges during network retries or duplicate submissions.
_Avoid_: Nonce, Transaction Token, Request Hash

**Gateway Refund**:
An automated monetary reversal executed against the payment gateway (Mercado Pago) returning funds to the Primary Guest's original payment rail.
_Avoid_: Charge reversal, payback, return

**Refundable Balance**:
The remaining net monetary balance of a Reservation eligible for refund, defined strictly as Total Price minus cumulative Refunded Amount.
_Avoid_: Available balance, remaining charge, credit

**Policy Retention**:
The portion of a settled **Quote** withheld upon cancellation according to cancellation policy terms rather than refunded. Excludes cancelled stays marked as unpaid or voided where no payment was ever collected.
_Avoid_: Cancellation penalty, forfeit, withheld fee

**Cancellation Settlement Adjustment**:
An administrative post-cancellation reconciliation of a **Cancelled Reservation**'s financial disposition—updating its refunded amount and **Policy Retention**, optionally dispatching an incremental **Gateway Refund**, or voiding it as unpaid with no payment collected—without reactivating stay status, calendar dates, or **Access Credentials**.
_Avoid_: Refund Edit, Retention Override, Cancel Fix, Re-cancel

**Gross Revenue**:
The realized monetary inflow from Reservations in Settlement Currency (COP) after deducting any Refunded Amount, including retained Policy Retention from Cancelled Reservations where applicable.
_Avoid_: Gross Earnings, Top-line Sales, Total Bookings Value, Turnover

**Operational Expense**:
A recorded monetary cost in Settlement Currency (COP) incurred on a specific calendar date to operate, maintain, clean, repair, or supply a single Property (`1606` or `1707`) or shared across the managed portfolio (`shared`, allocated 50/50 per Property in single-property evaluations).
_Avoid_: Operational Cost, Property Cost, Overhead, Bill, Outflow

**Expense Category**:
The canonical operational classification assigned to an Operational Expense: Cleaning & Turnover (`cleaning`), Condominium Administration (`hoa_admin`), Utilities & Telecom (`utilities`), Maintenance & Repairs (`maintenance`), Guest Supplies & Consumables (`supplies`), Payment Gateway & Platform Fees (`platform_fees`), Taxes, Insurance & Statutory (`taxes_insurance`), or Other Operational Expense (`other`).
_Avoid_: Cost Center, Expense Type, Ledger Account, Spend Tag

**Net Operating Income**:
The net financial performance of a Property or portfolio over a period in Settlement Currency (COP), defined as Gross Revenue minus Operational Expenses.
_Avoid_: Net Profit, Net Earnings, Bottom Line, Take-home Pay

**Parafiscal Taxable Base**:
The net commercial accommodation revenue for a Property over a period in Settlement Currency (COP) subject to the Parafiscal Contribution, consisting of realized revenue from Confirmed and Concluded commercial Reservations (excluding Policy Retention from Cancelled Reservations) after deducting the Property's prorated Cleaning Fee surcharge on Direct Reservations (`web` and `direct_manual`) while retaining full net host payouts on External OTA (`airbnb`) Reservations.
_Avoid_: Taxable Earnings, Net Tourism Income, FONTUR Base

**Parafiscal Contribution**:
The mandatory Colombian statutory tourism levy (*Contribución Parafiscal para la Promoción del Turismo*) administered by FONTUR and assessed at 2.5 per thousand (0.25%) of the Parafiscal Taxable Base per Property, rounded to the nearest unit in Settlement Currency (COP).
_Avoid_: Tourism Tax, FONTUR Tax, Parafiscal Fee, Levy

**Parafiscal Period**:
A calendar quarter (`Q1`: Jan–Mar, `Q2`: Apr–Jun, `Q3`: Jul–Sep, `Q4`: Oct–Dec) over which the Parafiscal Contribution is evaluated and declared per Property, with statutory liquidation due within the first 20 Colombian business days of the month following quarter close.
_Avoid_: Tax Quarter, Filing Window, Fiscal Trimester

**Parafiscal Settlement**:
The administrative compliance record for a specific Property (and its RNT registration) and Parafiscal Period, tracking the calculated Parafiscal Taxable Base, assessed Parafiscal Contribution, statutory due date, settlement status (`pending` or `settled`), settled amount, payment date, optional FONTUR filing reference, and the linked `taxes_insurance` Operational Expense.
_Avoid_: Tax Payment, FONTUR Receipt, Parafiscal Log

**External Confirmation Code**:
The authoritative reservation reference or confirmation token assigned to a stay by an external booking platform (e.g., Airbnb confirmation code `HMXXXXXXXX`), recorded on an External Reservation for operator cross-referencing and guest lookup.
_Avoid_: Airbnb Code, Partner ID, Booking Reference

### Channel Synchronization

**Channel Sync**:
The automated or administratively triggered bidirectional exchange of calendar availability between OceanViewFlats and external booking channels using the iCalendar protocol to prevent dual-booking conflicts.
_Avoid_: Calendar Sync, iCal Integration, Availability Mirror

**Channel Block**:
A period of calendar unavailability imported from an external Online Travel Agency (e.g., Airbnb) via calendar sync. Channel Blocks do not create Reservation records or Guest identities automatically, but may be onboarded into an External Reservation by an Admin User, which absorbs the Channel Block on the Reservation Ledger.
_Avoid_: External Reservation, Airbnb Booking, OTA Booking, Blackout Date

**Channel Block UID**:
The unique identifier of an iCalendar event imported from an external channel feed, recorded on an External Reservation to link the registered stay with its source Channel Block and display an onboarded status badge in administrative views.
_Avoid_: iCal ID, Event Token, Block Hash

**Channel Block Absorption**:
The automated subsumption of an imported iCalendar Channel Block by a matching External Reservation (or Direct Reservation) covering the identical date range on the Reservation Ledger, preventing redundant calendar conflicts.
_Avoid_: Block Merge, iCal Override, Calendar Deduplication

**Maintenance Block**:
A deliberate administrative unavailability hold applied to a Property's calendar for maintenance, repairs, or private host use. Maintenance Blocks do not create Reservation records, Guest identities, or financial transactions, but are projected onto Outbound Feeds to block external channels.
_Avoid_: Admin Block, Blackout Dates, Owner Hold

**Inbound Feed**:
An external calendar subscription periodically fetched by OceanViewFlats to identify and enforce Channel Blocks against direct checkout requests.
_Avoid_: Calendar Import, External Feed, Inbound iCal

**Outbound Feed**:
The dynamic iCalendar stream generated by OceanViewFlats providing external channels with real-time dates blocked by Direct Reservations and Maintenance Blocks. Outbound Feeds strictly exclude External Reservations whose source matches the target channel (e.g. excluding Airbnb reservations from Airbnb outbound feeds) to prevent circular booking loops.
_Avoid_: Calendar Export, ICS Feed, Availability Export

### Guest Onboarding & Fulfillment

**Guest Registry**:
The mandatory record of legal identification, ages, Primary Guest contact email, and vehicle details for all staying Guests required by building administration and regulatory compliance before Property access is granted. A private fulfillment workflow requiring a valid Reservation UID delivered out-of-band via Reservation Confirmation or External Guest Dispatch, and excluded from public browsing surfaces.
_Avoid_: Check-in Form, Registration Card, Guest List

**Guest Guide**:
The private digital handbook providing Access Credentials, arrival instructions, and house rules, requiring a valid Reservation UID and unlocked only after the Guest Registry is completed. Excluded from public browsing surfaces and distinct from a *Destination Guide*, which is public pre-booking editorial content about Santa Marta and Playa Salguero.
_Avoid_: Welcome Pack, House Manual, Instructions Page

**Access Credential**:
The temporal, cryptographically random PIN (`0XXXXXX#`) or smart-lock entry code that grants physical entry to the Property during the reserved dates.
_Avoid_: Door Password, Key Code, Room Key

### Editorial & Discovery

**Site Visitor**:
An anonymous, unauthenticated individual browsing public OceanViewFlats pages prior to holding a **Reservation**. Distinct from a **Guest** or **Primary Guest**, who is an identified individual associated with a specific **Reservation**.
_Avoid_: Visitor, User, Browser, Prospect, Traffic

**Booking Funnel**:
The progression of a **Site Visitor** through the direct reservation journey on OceanViewFlats, from **Property** discovery and date selection through **Quote** evaluation, **Pending Reservation** hold creation, and **Confirmed Reservation** settlement, including alternative exit paths via **Inquiry**, WhatsApp, or external OTA links.
_Avoid_: Conversion Path, Checkout Flow, Sales Pipeline, User Journey

**Demand Signal**:
An anonymized, PII-free behavioral indicator of **Site Visitor** intent or booking friction—such as desired stay dates, stay length in **Nights**, **Property** interest, minimum-stay rejections, or unavailable-date encounters—used to inform pricing, availability, and content decisions without identifying any individual.
_Avoid_: Lead Signal, Search Log, Clickstream, Telemetry Event

**Destination Guide**:
A public, multilingual editorial resource published by OceanViewFlats providing **Site Visitors** with authoritative local guidance on Playa Salguero, Santa Marta, remote work, day trips, and **Direct Reservation** procedures, connecting discovery queries to specific **Properties**. Distinct from the **Guest Guide**, which is private post-registration fulfillment documentation.
_Avoid_: Blog Post, Travel Manual, Guest Guide, Article, Guide Page

### Communications & Inquiries

**Inquiry**:
A pre-booking question or message submitted by a **Site Visitor** via the contact form. Inquiries may reference desired stay dates but never create a calendar hold or reservation record; **Site Visitors** must always complete direct checkout to book.
_Avoid_: Contact Message, Lead, Ticket, Support Request

**Guest Review**:
A verified post-stay rating and written evaluation submitted by a Guest for a specific Property, published on an external Online Travel Agency (e.g., Airbnb) or direct platform and surfaced on Property pages and structured data with verified attribution and publication date.
_Avoid_: Testimonial, Comment, Feedback, Blurb

**Reservation Confirmation**:
The automated transactional email dispatched to the Primary Guest upon payment settlement, containing confirmed stay dates, a payment receipt, and the mandatory link to complete the Guest Registry.
_Avoid_: Booking Receipt, Order Confirmation, Welcome Email

**External Guest Dispatch**:
The administrative generation and delivery of onboarding communications for guests arriving via external booking platforms, featuring a Stage 1 Guest Registry invitation (with a copyable bilingual message for OTA chat inboxes and optional direct email) followed by Stage 2 Access Dispatch once registration compliance is verified under ADR 0001.
_Avoid_: Airbnb Welcome Message, Check-in Email, Code Dispatch

**Registry Report**:
The administrative dispatch generated upon Guest Registry submission containing all registered occupant IDs, ages, and vehicle details, delivered to property management for condominium front-desk clearance.
_Avoid_: Check-in Summary, Guest Roster, Security Notification

**Access Dispatch**:
The communication issued only after the Guest Registry is submitted, delivering the Guest Guide link and temporal Access Credentials for physical property entry.
_Avoid_: Key Code Email, Door PIN Message, Welcome Packet

**Cancellation Notice**:
The automated transactional communication dispatched to the Primary Guest when a Reservation is voided or cancelled, itemizing voided stay dates, financial settlement accounting (Refunded Amount vs. Policy Retention), and customer support channels.
_Avoid_: Cancellation Receipt, Refund Email, Drop Notice

**Condominium Administration Portal**:
The external property management and building reception system (Huésped Manager) utilized by security and front-desk personnel at Edificio Salguero Sunset to verify guest occupancy authorizations, register vehicles, and enforce statutory local building compliance.
_Avoid_: External Tool, Third-party Form, Salguero App, Huesped Manager

**Condominium Clearance Sync**:
The automated or administratively retried integration process that transmits verified Guest Registry stay parameters, vehicle plates, and registered occupant identities to the Condominium Administration Portal upon Guest Registry submission or manual administrative verification under ADR 0001 and ADR 0008.
_Avoid_: Reception Push, Front Desk Export, Building Registration

**Condominium Clearance Number**:
The authoritative external numeric tracking sequence (`consecutivo` / `last_id`) issued by the Condominium Administration Portal upon successful reservation and guest registration, recorded on the reservation audit dossier for front-desk cross-referencing and verification.
_Avoid_: Registration ID, External Consecutivo, Booking Voucher Number

### Administration & Operations

**Data Controller**:
The legal entity and registered tourism operator (OceanViewFlats — Manuel Enrique Herrera, RNT #268781 and RNT #270413) legally responsible for determining the purposes and means of processing personal data under Colombian Statutory Law 1581 of 2012.
_Avoid_: Data Owner, Privacy Admin, Site Operator, Processor

**Personal Data Authorization**:
The prior, express, and informed consent granted by a Primary Guest or prospective visitor authorizing the collection, storage, use, and statutory transmission of personal data under the Data Processing Policy, recorded with an immutable timestamp, policy version, and client IP address.
_Avoid_: Terms Acceptance, Privacy Checkbox, GDPR Consent, Opt-in

**Data Processing Policy**:
The authoritative public legal document (*Política de Tratamiento de Datos Personales*) defining the Data Controller's identity, processing purposes, data transfers, retention periods, and procedures for exercising Habeas Data rights under Colombian Law 1581 of 2012 and Decree 1377 of 2013.
_Avoid_: Terms of Service, Legal Disclaimer, Cookie Policy

**Minor Guardian Attestation**:
The mandatory declaration by the Primary Guest confirming parental authority (*patria potestad*) or written legal representation when registering any Guest under 18 years of age or bearing a minor identification document, enforcing Colombian Law 1581 of 2012 (Art. 7) and ESCNNA hospitality prevention statutes (Law 679 of 2001).
_Avoid_: Child Waiver, Age Checkbox, Minor Release

**PII Redaction**:
The irreversible replacement or masking of personal identification documents, contact details, and vehicle records across secondary logs, emails, or concluded stays once their operational and statutory retention purpose has expired or upon a valid suppression request.
_Avoid_: Record Deletion, Hard Delete, Data Wipe

**Admin Console**:
The isolated administrative web application (`admin.oceanviewflats.com`) through which Admin Users manage Reservations, Seasonal Rate Tiers, Maintenance Blocks, Channel Sync, Operational Expenses, Financial Reports, and Audit Logs.
_Avoid_: Admin Platform, Admin Portal, Backoffice, Control Panel

**Admin User**:
An authorized internal operator possessing authenticated credentials to manage Reservations, Access Credentials, rates, and calendar blocks.
_Avoid_: Staff, Employee, Operator, Superuser

**Audit Log**:
An immutable administrative record capturing operational actions (such as door PIN overrides, cancellations, refunds, rate updates, or webhook settlements), attributing the change to an Admin User or System actor with timestamps and before/after payload diffs. Access to the Audit Log interface is restricted strictly to Admin Users with admin or superadmin roles.
_Avoid_: History, Activity Feed, Event Log, Change Trail

**Audit Log Inspector**:
The slide-over administrative inspection drawer that displays before-and-after state transitions, actor attribution, client IP and user agent metadata, and deep links to audited domain entities.
_Avoid_: Detail Modal, Log Popup, Change Viewer

**Reservation Editor**:
The administrative modal interface consolidating a Confirmed Reservation's contractual details, Occupancy Override capacity, vehicle registration, and Guest Registry occupant roster for unified consultation and modification by an Admin User.
_Avoid_: Edit Booking Popup, Guest List Editor, Reservation Form

**Property Filter**:
The administrative UI selector used across operational interfaces (rates, calendar holds, reservations) to scope records by Property. Always labeled "Property" in administrative views in strict adherence to canonical entity language.
_Avoid_: Unit Filter, Unit Tab, Apartment Switcher, Listing Selector

**Dashboard Hub**:
The central administrative landing view (`/`) aggregating critical real-time operational information: 7-day arrivals and departures, operational alerts, active Property rates and seasonal rate tier transitions, and scheduled calendar blocks across all managed properties.
_Avoid_: Admin Home, Overview Page, Control Center, Portal, Landing Page

**Operational Alert**:
A high-priority actionable indicator surfaced on the **Dashboard Hub** and via **Admin Notifications** for active or upcoming stays or statutory obligations (when not administratively dismissed), specifically highlighting un-onboarded **Channel Blocks** requiring **External Reservation** creation, **Confirmed Reservations** with upcoming arrival dates whose **Guest Registry** has not yet been submitted, **Confirmed Reservations** whose **Condominium Clearance Sync** has failed, or closed **Parafiscal Periods** whose **Parafiscal Settlement** remains unsettled.
_Avoid_: Warning, System Notification, Todo, Action Item

**Admin Notification**:
An automated email communication dispatched to eligible **Admin Users** regarding upcoming stays, **Operational Alerts**, transactional reservation events, system or payment anomalies, or periodic **Financial Reports**, strictly bounded by each user's role ceiling and **Notification Preferences**.
_Avoid_: Staff Email, Host Alert, System Mail, Backoffice Notification

**Operational Digest**:
A scheduled daily **Admin Notification** summarizing imminent **Check-in Dates**, **Check-out Dates**, **Turnover Indicators**, and active **Operational Alerts**, suppressed automatically when no actionable items exist.
_Avoid_: Daily Summary, Morning Email, Schedule Digest

**Monthly Financial Digest**:
A scheduled start-of-month **Admin Notification** dispatched exclusively to privileged **Admin Users** summarizing the closed calendar month's **Financial Report**, unpriced **External Reservations**, and **Parafiscal Settlement** compliance status.
_Avoid_: End-Month Report, Earnings Email, Monthly Statement

**Notification Preference**:
A per-**Admin User** subscription setting governing which role-permitted **Admin Notification** categories the operator receives.
_Avoid_: Alert Settings, Email Subscription, Mail Opt-in

**Occupancy Heatmap**:
The high-density, multi-month calendar matrix on the Dashboard Hub rendering daily occupancy levels, turnarounds, and reservation statuses across managed properties over a seven-month horizon.
_Avoid_: Contribution Graph, Activity Calendar, Booking Grid, Availability Table

**Reservation Calendar**:
The interactive multi-**Property** horizontal timeline in the **Admin Console** displaying **Confirmed Reservations**, **Concluded Reservations**, **Pending Reservations**, **Maintenance Blocks**, and un-onboarded **Channel Blocks** alongside **Turnover Indicators**, **Operational Warning Indicators**, **Seasonal Rate Tiers**, **Colombian Statutory Holidays**, and **Parafiscal Period** statutory due dates.
_Avoid_: Booking Calendar, Tape Chart, Schedule Grid, Availability Chart

**Colombian Statutory Holiday**:
An official national public holiday established under Colombian Law 51 of 1983 (*Ley Emiliani*), excluded from business-day counts when calculating **Parafiscal Period** liquidation due dates and highlighted on the **Reservation Calendar** as a peak-demand signal.
_Avoid_: National Holiday, Festivo, Bank Holiday, Public Holiday

**Occupancy Level**:
The quantitative measurement of property capacity utilized on a given calendar date (e.g. 0/2 vacant, 1/2 partial, 2/2 full occupancy across all properties, or binary occupancy when filtered to a single Property).
_Avoid_: Heat Level, Fill Rate, Booking Score

**Turnover Indicator**:
A visual operational marker indicating that a Check-out Date and Check-in Date coincide on the same calendar date for a given Property, requiring same-day turnaround cleaning and inspection.
_Avoid_: Same-day Switch, Turnaround Flag, Double Day

**Operational Warning Indicator**:
A visual operational marker displayed on a current or future **Occupancy Heatmap** date cell or **Reservation Calendar** bar signifying an active, non-dismissed **Operational Alert** (such as an upcoming **Confirmed Reservation** with an incomplete **Guest Registry**, a failed **Condominium Clearance Sync**, or an un-onboarded **Channel Block**).
_Avoid_: Warning Dot, Error Badge, Alert Pin

**Financial Report**:
The dedicated administrative analytical view in the Admin Console restricted to `admin` and `superadmin` roles that aggregates and slices Gross Revenue, Operational Expenses, Net Operating Income, Parafiscal Contributions, Parafiscal Settlements, and occupancy performance across properties, time dimensions, and booking sources.
_Avoid_: Earnings Page, Accounting Dashboard, Revenue Sheet, Finance Tab

**Available Night**:
A calendar Night on a specific Property within a reporting period that is open for commercial guest rental, excluding distinct calendar Nights blocked solely by Maintenance Blocks or owner personal stays.
_Avoid_: Total Calendar Night, Capacity Day, Open Slot

**Occupied Night**:
An Available Night on a specific Property occupied by a commercial Confirmed Reservation or Concluded Reservation.
_Avoid_: Booked Day, Stay Day, Rented Night

**Average Daily Rate**:
The mean realized accommodation revenue earned per priced Occupied Night in Settlement Currency (COP), excluding zero-price stays and retained cancellation Policy Retention.
_Avoid_: Mean Nightly Price, Average Stay Value, Daily Average

**RevPAR**:
Revenue Per Available Night in Settlement Currency (COP), measuring total realized Gross Revenue divided by total Available Nights for a Property or portfolio over a reporting period.
_Avoid_: Revenue Per Unit, Daily Yield, Net Yield

**Booking Source**:
The origination channel classification of a Reservation, grouped into Direct Online (`web`), Direct Manual (`bank_transfer`, `cash`, `manual_override`), External OTA (`airbnb`), and non-commercial Owner Stay (`owner_stay`).
_Avoid_: Sales Channel, Platform Type, Origin Code

