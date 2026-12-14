<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HarvestListing;
use App\Models\HarvestOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HarvestMarketplaceController extends Controller
{
    public function myListings(Request $request)
    {
        $listings = HarvestListing::query()
            ->where('farmer_id', $request->user()->id)
            ->withCount('orders')
            ->latest('created_at')
            ->paginate(25);

        return response()->json(['data' => $listings]);
    }

    public function incomingOrders(Request $request)
    {
        $orders = HarvestOrder::query()
            ->with('listing')
            ->whereHas('listing', fn ($query) => $query->where('farmer_id', $request->user()->id))
            ->latest('created_at')
            ->paginate(50);

        return response()->json(['data' => $orders]);
    }

    public function outgoingOrders(Request $request)
    {
        $orders = HarvestOrder::query()
            ->with('listing')
            ->where('buyer_id', $request->user()->id)
            ->latest('created_at')
            ->paginate(50);

        return response()->json(['data' => $orders]);
    }

    public function storeListing(Request $request)
    {
        $validated = $request->validate([
            'farmer_phone' => 'nullable|string|max:30',
            'crop_name' => 'required|string|max:120',
            'category' => 'required|string|max:80',
            'quantity_tons' => 'required|numeric|min:0.001|max:100000',
            'price_per_kg' => 'required|numeric|min:0.01|max:100000000',
            'region' => 'required|string|max:120',
            'district' => 'required|string|max:120',
            'ward_or_village' => 'required|string|max:160',
            'harvest_date' => 'required|date',
            'image_url' => 'nullable|url|max:2048',
            'description' => 'nullable|string|max:2000',
        ]);

        if (
            !empty($validated['image_url'])
            && !str_starts_with(strtolower($validated['image_url']), 'https://')
        ) {
            throw ValidationException::withMessages([
                'image_url' => ['Use an HTTPS image URL.'],
            ]);
        }

        $farmer = $request->user();
        $phone = $farmer->phone ?: ($validated['farmer_phone'] ?? null);
        if (!$phone) {
            throw ValidationException::withMessages([
                'farmer_phone' => ['Add a contact phone number to your account or enter one for this harvest listing.'],
            ]);
        }

        $imageUrl = $validated['image_url'] ?? null;

        $quantityTons = (float) $validated['quantity_tons'];
        $listing = HarvestListing::create([
            'farmer_id' => $farmer->id,
            'farmer_name' => $farmer->name,
            'farmer_phone' => $phone,
            'is_verified' => false,
            'crop_name' => $validated['crop_name'],
            'category' => $validated['category'],
            'quantity_tons' => $quantityTons,
            'quantity_bags_100kg' => round($quantityTons * 10, 2),
            'price_per_kg' => $validated['price_per_kg'],
            'region' => $validated['region'],
            'district' => $validated['district'],
            'ward_or_village' => $validated['ward_or_village'],
            'harvest_date' => $validated['harvest_date'],
            'image_url' => $imageUrl,
            'description' => $validated['description'] ?? null,
            'status' => 'available',
        ]);

        $listing->refresh();

        return response()->json(['data' => $listing], 201);
    }

    public function storeOrder(Request $request)
    {
        $validated = $request->validate([
            'listing_id' => 'required|integer|exists:harvest_listings,id',
            'buyer_phone' => 'nullable|string|max:30',
            'buyer_region' => 'required|string|max:120',
            'requested_tons' => 'required|numeric|min:0.001|max:100000',
            'offered_price_per_kg' => 'nullable|numeric|min:0.01|max:100000000',
            'notes' => 'nullable|string|max:2000',
        ]);

        $buyer = $request->user();
        $phone = $buyer->phone ?: ($validated['buyer_phone'] ?? null);
        if (!$phone) {
            throw ValidationException::withMessages([
                'buyer_phone' => ['Add a contact phone number to your account or enter one for this order.'],
            ]);
        }

        $order = DB::transaction(function () use ($validated, $buyer, $phone) {
            $listing = HarvestListing::query()
                ->whereKey($validated['listing_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $requestedTons = (float) $validated['requested_tons'];

            if ($listing->status !== 'available' || $requestedTons > (float) $listing->quantity_tons) {
                throw ValidationException::withMessages([
                    'requested_tons' => ['The requested amount is greater than the currently available harvest.'],
                ]);
            }
            if ((int) $listing->farmer_id === (int) $buyer->id) {
                throw ValidationException::withMessages([
                    'listing_id' => ['You cannot place an order on your own listing.'],
                ]);
            }

            $offeredPrice = (float) ($validated['offered_price_per_kg'] ?? $listing->price_per_kg);

            return HarvestOrder::create([
                'buyer_id' => $buyer->id,
                'listing_id' => $listing->id,
                'buyer_name' => $buyer->name,
                'buyer_phone' => $phone,
                'buyer_region' => $validated['buyer_region'],
                'requested_tons' => $requestedTons,
                'offered_price_per_kg' => $offeredPrice,
                'total_amount' => round($requestedTons * 1000 * $offeredPrice, 2),
                'notes' => $validated['notes'] ?? null,
                'status' => 'pending',
            ]);
        });

        return response()->json(['data' => $order->refresh()->load('listing')], 201);
    }

    public function destroyListing(Request $request, HarvestListing $listing)
    {
        DB::transaction(function () use ($request, $listing) {
            $lockedListing = HarvestListing::query()
                ->whereKey($listing->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless((int) $lockedListing->farmer_id === (int) $request->user()->id, 404);

            if ($lockedListing->status !== 'available') {
                throw ValidationException::withMessages([
                    'listing' => ['Only available listings can be deleted.'],
                ]);
            }

            if ($lockedListing->orders()->exists()) {
                throw ValidationException::withMessages([
                    'listing' => ['This listing has order history and cannot be deleted.'],
                ]);
            }

            $lockedListing->delete();
        });

        return response()->json(['message' => 'Harvest listing deleted.']);
    }

    public function decideOrder(Request $request, HarvestOrder $order)
    {
        $validated = $request->validate([
            'decision' => 'required|in:accepted,cancelled,completed',
        ]);

        $order = DB::transaction(function () use ($request, $order, $validated) {
            $lockedOrder = HarvestOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();
            $listing = HarvestListing::query()
                ->whereKey($lockedOrder->listing_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless((int) $listing->farmer_id === (int) $request->user()->id, 404);

            if ($validated['decision'] === 'accepted') {
                if ($lockedOrder->status !== 'pending') {
                    throw ValidationException::withMessages(['decision' => ['Only pending orders can be accepted.']]);
                }

                $remainingTons = (float) $listing->quantity_tons - (float) $lockedOrder->requested_tons;
                if ($remainingTons < -0.0005) {
                    throw ValidationException::withMessages([
                        'decision' => ['There is not enough harvest remaining to accept this order.'],
                    ]);
                }

                $listing->quantity_tons = max(0, $remainingTons);
                $listing->quantity_bags_100kg = round(max(0, $remainingTons) * 10, 2);
                $listing->status = $remainingTons <= 0.0005 ? 'sold' : 'available';
                $listing->save();
                $lockedOrder->status = 'accepted';
            } elseif ($validated['decision'] === 'cancelled') {
                if ($lockedOrder->status !== 'pending') {
                    throw ValidationException::withMessages(['decision' => ['Only pending orders can be declined.']]);
                }
                $lockedOrder->status = 'cancelled';
            } else {
                if ($lockedOrder->status !== 'accepted') {
                    throw ValidationException::withMessages(['decision' => ['Only accepted orders can be completed.']]);
                }
                $lockedOrder->status = 'completed';
            }

            $lockedOrder->save();

            return $lockedOrder->load('listing');
        });

        return response()->json(['data' => $order]);
    }
}
