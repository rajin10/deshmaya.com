<?php

namespace Database\Seeders;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class BlogContentSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [];

        foreach ([
            'export-guide' => 'Export Guide',
            'quality' => 'Quality',
            'trade' => 'Trade',
            'sourcing' => 'Sourcing',
            'packaging' => 'Packaging',
        ] as $slug => $name) {
            $categories[$slug] = BlogCategory::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'is_active' => true],
            );
        }

        $posts = [
            [
                'slug' => 'guide-to-exporting-agricultural-products',
                'title' => 'A practical guide to exporting agricultural products',
                'category' => 'export-guide',
                'excerpt' => 'From product selection and quality checks to documentation and delivery, here is what importers should consider before placing an international order.',
                'image' => 'images/features/home-shipment.jpg',
                'date' => '2026-11-20',
                'featured' => true,
                'body' => <<<'HTML'
<p>Successful agricultural exports start with clear communication. Before an order is confirmed, the buyer and supplier should agree on the product variety, grade, size, maturity, packaging, quantity, delivery window and destination requirements. A written specification gives both sides a shared reference from sourcing through final inspection.</p>
<h2>Confirm the product and its requirements</h2>
<p>Ask for current availability, harvest timing and representative product photographs. Fresh produce is seasonal, so the exact variety and quantities available can change during the year. Confirm permitted treatments, labeling rules and any destination-market requirements with the relevant authorities or your customs adviser before shipment.</p>
<h2>Plan quality checks and packaging together</h2>
<p>Agree on measurable quality points such as acceptable size range, color, visible defects and ripeness. Discuss how samples will be approved and how goods will be inspected before dispatch. Packaging should protect the product while allowing suitable airflow and handling. Carton strength, ventilation, net weight and labels should all be matched to the commodity and journey.</p>
<h2>Prepare documents and delivery milestones</h2>
<p>Commercial invoices, packing lists, origin evidence and plant-health documents may be needed depending on the product and destination. The exact document set is shipment-specific. Confirm who prepares each item and when copies must be reviewed. Also align the shipping method, cut-off dates, temperature handling and the person responsible for updates at each milestone.</p>
<p>A dependable first order is built on realistic timing, agreed specifications and clear records. Keep communication open from sourcing to delivery, and document any changes before goods are packed. This makes later orders easier to plan and helps both buyer and supplier build a consistent working relationship.</p>
HTML,
            ],
            [
                'slug' => 'choose-fresh-produce-that-travels-well',
                'title' => 'How to choose fresh produce that travels well',
                'category' => 'quality',
                'excerpt' => 'The key quality markers buyers can look for to maintain freshness throughout long-distance transport.',
                'image' => 'images/Vegetable list/carrot/c74fc84d79457a9fa8fe4d94735bc5f9.jpg',
                'date' => '2026-11-18',
                'featured' => false,
                'body' => <<<'HTML'
<p>Produce that looks appealing at packing must also be suitable for the journey ahead. Buyers can improve consistency by setting product specifications before sourcing and considering the route, handling time and expected arrival conditions—not just the appearance at dispatch.</p>
<h2>Set clear maturity and grading standards</h2>
<p>Define variety, size range, color, firmness and acceptable surface marks for each order. The right maturity depends on the crop and transit time: some items need to be picked firm enough to handle shipping, while others are best selected closer to eating quality. A reference sample or a simple photo guide helps suppliers and inspectors apply the same standard.</p>
<h2>Check condition and handling</h2>
<p>Look for clean, sound produce without soft spots, bruising, cuts or signs of decay. Freshness also depends on careful harvesting and minimizing the time between picking and cooling or packing. Ask how lots are sorted, how rejected items are separated and how cartons are protected from crushing during handling.</p>
<h2>Match packaging to the commodity</h2>
<p>Packaging should support ventilation, prevent excessive movement and withstand stacking. The best carton and liner depend on the product, route and shipping conditions. Ask for the proposed pack dimensions, net weight and ventilation details, then confirm that the label and handling marks match the agreed order.</p>
<p>Use a pre-shipment check to compare the packed lot with the approved specification. Record the date, batch, quantity and any agreed exceptions. Because produce and destination rules vary, confirm final quality limits and handling instructions with the supplier and your import adviser for every shipment.</p>
HTML,
            ],
            [
                'slug' => 'origin-certificates-and-export-paperwork',
                'title' => 'Understanding origin certificates and export paperwork',
                'category' => 'trade',
                'excerpt' => 'A simple overview of the documents commonly reviewed during agricultural import and export.',
                'image' => 'images/features/about-farmers.jpg',
                'date' => '2026-11-14',
                'featured' => false,
                'body' => <<<'HTML'
<p>Export paperwork records what is being shipped, who is buying and selling it, and how the goods are prepared for transport. The required documents depend on the commodity, origin, destination and trade terms, so importers should confirm the final checklist with their customs broker and relevant authorities before the shipment is booked.</p>
<h2>Know the purpose of each document</h2>
<p>A commercial invoice describes the transaction and declared value. A packing list details carton counts, weights and packing information. Transport documents record the carrier and shipment movement. A certificate of origin, when required, identifies where goods originate and may support customs procedures or a buyer’s record keeping.</p>
<h2>Check plant-health requirements early</h2>
<p>Fresh plant products may require a phytosanitary certificate or other official inspection documents. Requirements can change by product and destination, including permits, additional declarations, treatment rules or approved inspection procedures. Start this check early rather than assuming a previous shipment used the same documents.</p>
<h2>Review details before dispatch</h2>
<p>Names, addresses, product descriptions, quantities, weights, package marks and transport references should be consistent across the document set. Ask for draft copies when available and resolve discrepancies before the originals are issued. Keep a clear copy of the final approved documents with the shipment records.</p>
<p>This overview is for general information and is not a substitute for official advice. The exporter, importer and their customs or compliance advisers should agree responsibilities and verify current rules for every destination and shipment.</p>
HTML,
            ],
            [
                'slug' => 'bangladesh-seasonal-produce-sourcing-guide',
                'title' => 'Bangladesh’s seasonal produce: what to source and when',
                'category' => 'sourcing',
                'excerpt' => 'Plan sourcing around local harvest seasons for better availability, value and consistent quality.',
                'image' => 'images/Vegetable list/Onion/36700-0w0h0_Organic_Red_Onion_From_Italy.jpg',
                'date' => '2026-11-10',
                'featured' => false,
                'body' => <<<'HTML'
<p>Seasonal sourcing helps buyers plan around natural harvest windows, local availability and changing volumes. Bangladesh grows a wide range of fruits and vegetables across different regions, but harvest timing varies with weather, variety and growing conditions. A seasonal calendar is a useful starting point—not a guarantee of any specific quantity or shipping date.</p>
<h2>Plan with a current availability check</h2>
<p>Before issuing a purchase order, ask suppliers which varieties are currently being harvested, the expected weekly volume and the likely end of the season. A product’s peak period can differ across growing areas. For a recurring program, discuss whether nearby harvest windows or alternative varieties can support continuity.</p>
<h2>Align quality, volume and delivery</h2>
<p>Harvest season can affect size, maturity and supply volume. Share your specifications and delivery window early so suppliers can assess whether the requested grade and quantity are realistic. Build time for sample approval and pre-shipment checks, especially when planning a new product or a first order.</p>
<h2>Keep a flexible sourcing calendar</h2>
<p>Weather and field conditions can shift harvest schedules. Maintain regular communication with your supplier and reconfirm availability before booking transport. If a change is needed, agree on the product, quantity or timing in writing before packing begins.</p>
<p>For the most reliable plan, use a current crop and shipment update for each order. Final availability, specifications and documentation should always be confirmed with the supplier and checked against the buyer’s destination requirements.</p>
HTML,
            ],
            [
                'slug' => 'packaging-that-protects-produce-in-transit',
                'title' => 'Packaging choices that protect produce in transit',
                'category' => 'packaging',
                'excerpt' => 'Learn how ventilation, cushioning and carton selection help reduce damage during shipment.',
                'image' => 'images/banners/products.webp',
                'date' => '2026-11-06',
                'featured' => false,
                'body' => <<<'HTML'
<p>Good packaging is designed around the product and the route. It needs to protect produce from impact and compression while supporting airflow and practical handling. There is no single carton that suits every crop: weight, shape, moisture, stacking height and transport conditions all influence the best pack.</p>
<h2>Choose the right carton and pack size</h2>
<p>Confirm carton dimensions, material strength, net weight and stacking expectations with the supplier. A carton should be strong enough for the planned stacking load without making each pack unnecessarily heavy. The product should fit securely, with enough protection to reduce movement but not so much pressure that it is bruised.</p>
<h2>Consider ventilation and liners</h2>
<p>Ventilation openings can support air movement where required, while liners or cushioning may help protect delicate items. Their design should be appropriate to the commodity and the transport environment. Any change to holes, liners or packing density should be reviewed against the product’s needs and the buyer’s handling plan.</p>
<h2>Make labels and handling clear</h2>
<p>Agree on carton markings, product name, origin, batch identification, weight and any buyer-specific labels before packing. Labels should be legible and consistent with the commercial documents. Confirm language and regulatory information for the destination market rather than relying on a previous shipment’s template.</p>
<p>Review a sample pack or packing photographs before a large order is prepared. For new products and routes, discuss the pack with the logistics provider and importer so that the design works from packing through final handling.</p>
HTML,
            ],
            [
                'slug' => 'traceability-from-farm-to-final-shipment',
                'title' => 'Traceability matters: from farm to final shipment',
                'category' => 'quality',
                'excerpt' => 'Why clear sourcing records and batch-level information are becoming essential for global buyers.',
                'image' => 'images/Vegetable list/cabbage/2416b974b82a8ad589456bdaa37c3b35.jpg',
                'date' => '2026-11-02',
                'featured' => false,
                'body' => <<<'HTML'
<p>Traceability is the ability to connect a product lot with the records created as it moves through sourcing, packing and dispatch. Clear batch information makes it easier for buyers and suppliers to answer routine questions, investigate a quality concern and keep order details organized.</p>
<h2>Record the key handoffs</h2>
<p>Useful records may include the supplier or growing area, harvest or receipt date, product and grade, sorting or packing date, batch identifier and carton count. The exact level of detail depends on the commodity, buyer program and destination rules. Agree on the information to be captured before the first shipment.</p>
<h2>Keep lot identifiers consistent</h2>
<p>A lot code should connect the packed cartons with the relevant inspection notes and shipment documents. Make sure the code is readable on the package and appears consistently in the records shared with the buyer. If lots are combined or split, document how the new packed units relate to the source lots.</p>
<h2>Use records to improve the next order</h2>
<p>After delivery, feedback about condition, packaging or timing can be compared with the relevant batch and shipment details. This helps both sides identify where a specification or process needs clarification. Store records securely and share them only with the people who need them for the order.</p>
<p>Traceability practices vary by product and market. Buyers should confirm applicable legal requirements with their compliance advisers and agree with suppliers how long records are retained and how they can be requested.</p>
HTML,
            ],
            [
                'slug' => 'first-international-produce-shipment-checklist',
                'title' => 'Preparing for a first international produce shipment',
                'category' => 'trade',
                'excerpt' => 'A buyer’s checklist covering specifications, timelines, inspections, documentation and communication.',
                'image' => 'images/banners/export-markets.jpg',
                'date' => '2026-10-28',
                'featured' => false,
                'body' => <<<'HTML'
<p>A first shipment is easier to manage when key decisions are made before produce is sourced. This checklist helps buyers organize the conversation with a supplier, logistics provider and customs adviser. Exact requirements vary by product, route and destination, so use it as a planning aid rather than a complete regulatory checklist.</p>
<h2>Before confirming the order</h2>
<ul><li>Confirm product variety, grade, size, maturity and acceptable defects.</li><li>Agree quantity, packaging, net weight, labels and delivery terms.</li><li>Request current availability and a realistic sourcing and packing schedule.</li><li>Review sample approval and pre-shipment inspection arrangements.</li></ul>
<h2>Before booking transport</h2>
<ul><li>Check import permits, plant-health rules and documentation with your adviser.</li><li>Confirm the shipping method, expected transit time and handling instructions.</li><li>Share consignee details and agree who prepares and checks each document.</li><li>Align shipment milestones, cut-off dates and update contacts.</li></ul>
<h2>Before dispatch and after arrival</h2>
<ul><li>Review final packing information and draft documents for consistent details.</li><li>Keep the approved specification, inspection notes and batch references together.</li><li>Arrange arrival handling and notify the responsible receiving contact.</li><li>Share delivery feedback to improve the next order.</li></ul>
<p>For a first order, clear expectations matter more than rushing. Discuss open questions early, confirm changes in writing and leave enough time for official checks. Your supplier and local import adviser can help confirm which steps apply to your particular shipment.</p>
HTML,
            ],
        ];

        foreach ($posts as $postData) {
            $post = BlogPost::query()->firstOrCreate(
                ['slug' => $postData['slug']],
                [
                    'blog_category_id' => $categories[$postData['category']]->id,
                    'title' => $postData['title'],
                    'excerpt' => $postData['excerpt'],
                    'body' => $postData['body'],
                    'author_name' => 'Deshmaya Export Team',
                    'status' => 'published',
                    'is_featured' => $postData['featured'],
                    'published_at' => Carbon::parse($postData['date']),
                ],
            );

            $imagePath = public_path($postData['image']);

            if (! $post->hasMedia('featured') && is_file($imagePath)) {
                $post->addMedia($imagePath)
                    ->preservingOriginal()
                    ->toMediaCollection('featured', 'public');
            }
        }
    }
}
