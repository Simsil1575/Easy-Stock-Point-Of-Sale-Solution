# Discount Management Module

## Overview
Complete discount module with CRUD operations, quantity limits, and automatic tracking.

## Features

### 1. **Bulk Discount Application**
- Select multiple products at once
- Apply discount percentage (0-100%)
- Set start and end dates for discount period
- Optional quantity limit (discount deactivates after X items sold)

### 2. **Smart Quantity Tracking**
- Track how many discounted items have been sold
- Automatically deactivate discount when quantity limit is reached
- Display sold/limit ratio in discount management page
- Real-time quantity updates during checkout

### 3. **Filter & Search**
- Filter by status: Active, Scheduled, Expired, No Discount, Quantity Limited
- Filter by product category
- Search by product name or barcode
- Multiple filter combinations

### 4. **Status Indicators**
- **Active** - Discount currently running (green badge)
- **Scheduled** - Discount starts in the future (blue badge with clock icon)
- **Expired** - Discount period ended (gray badge)
- **Qty Reached** - Quantity limit hit (red badge)

### 5. **Statistics Dashboard**
- Total products count
- Active discounts count
- Scheduled discounts count
- Expired discounts count

## Access Points

### Admin Operations Center
- New "Discounts" card in Inventory section
- Red tags icon with red accent
- Click to open discount management

### Direct URL
```
/admin/discounts
```

## How to Use

### Apply Discount to Multiple Products

1. Navigate to **Admin Operations Center → Discounts**
2. Use filters to find products (optional)
3. **Select products**:
   - Check individual checkboxes
   - Or click "Select All" to select all visible products
4. Click **"Apply Discount"** button
5. Enter:
   - **Discount Percentage** (e.g., 15%)
   - **Start Date** (when discount becomes active)
   - **End Date** (when discount expires)
   - **Quantity Limit** (optional - leave empty for unlimited)
6. Click **"Apply Discount"** to save

### Remove Discounts

1. Select products with discount
2. Click **"Remove Discount"** button
3. Confirm removal
4. Discount settings and sold counters are reset

### Quantity Limit Feature

**Example**: 20% off on 100 bottles of water

1. Set Discount: **20%**
2. Set Quantity Limit: **100**
3. Discount Qty Sold starts at **0**
4. Each time a bottle is sold, counter increments
5. When counter reaches **100**, discount automatically deactivates
6. Product reverts to regular price on POS

## Technical Implementation

### Database Schema

New columns added to `products` table:
```sql
discount_qty_limit INTEGER DEFAULT NULL    -- Max discounted items to sell
discount_qty_sold INTEGER DEFAULT 0        -- Counter of sold discounted items
```

Existing discount columns:
```sql
discount REAL DEFAULT 0                    -- Discount percentage
discount_start TEXT DEFAULT NULL           -- Start date (Y-m-d format)
discount_end TEXT DEFAULT NULL             -- End date (Y-m-d format)
```

### Automatic Tracking

**When a sale occurs**:
1. `receipt.php` processes the transaction
2. `incrementDiscountSoldQuantities()` function is called
3. For each item sold:
   - Check if product has active discount with quantity limit
   - If yes, increment `discount_qty_sold` counter
   - Log when limit is reached

**On POS display**:
1. `home.php` fetches products with discount columns
2. Before showing discount badge, checks:
   - Is discount period active? (date range check)
   - Is quantity limit reached? (compare sold vs limit)
3. Only shows discount if both checks pass

### Files Modified/Created

**New Files**:
- `/admin/discounts.php` - Main discount management page
- `/apply_discount_at_pos.php` - Discount logic helpers
- `/update_discount_tracking.php` - Tracking utilities (deprecated, use apply_discount_at_pos.php)

**Modified Files**:
- `/admin/admin-center.php` - Added Discounts card
- `/receipt.php` - Added discount tracking on checkout
- `/home.php` - Updated to fetch and check discount quantities

## Styling

Uses existing POS styling:
- **Teal** (#0d9488) - Primary action buttons
- **Red** (#dc2626) - Remove/delete actions, discount badges
- **Gray** - Neutral elements
- **No purple buttons** - Avoided "AI slop" colors

## Example Use Cases

### Flash Sale
- 30% off selected drinks
- Dates: Dec 10-12
- No quantity limit
- Automatic expiry after Dec 12

### Limited Stock Clearance
- 50% off old inventory
- Only first 50 units
- Once 50 sold, discount stops
- Tracks exact quantity sold

### Weekly Specials
- 10% off burgers
- Every Monday
- Set new discount each week
- Remove on Sunday

### Holiday Promotion
- 25% off gift items
- Dec 20 - Dec 31
- 200 unit limit
- Monitor remaining units

## Notes

- Discounts apply at checkout automatically
- POS displays discounted price in real-time
- Receipt shows both original and discounted prices
- Quantity tracking happens in background (transparent to cashier)
- Expired discounts remain in system (filterable)
- Can reactivate expired discount by updating dates
- Multiple products can have different discount settings
- Quantity sold counter resets when removing/reapplying discount

## Support

For issues or questions:
1. Check discount status in management page
2. Verify dates are correct (not in past)
3. Check if quantity limit reached
4. Review error logs if tracking fails
5. Ensure database has new columns (runs auto-migration)
