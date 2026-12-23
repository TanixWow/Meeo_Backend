<?php

namespace App\Http\Controllers;

use App\Models\AdminActivity;
use App\Models\Payments;
use App\Models\Rented;
use App\Models\VendorDetails;
use App\Services\StallRateHistoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VendorPaymentController extends Controller
{
    protected $rateHistoryService;

    public function __construct(StallRateHistoryService $rateHistoryService)
    {
        $this->rateHistoryService = $rateHistoryService;
    }

    /**
     * Get all vendors with their rented stalls and payment information
     */
    public function index()
    {
        $today = now();
        $currentYear = $today->year;
        $yearStart = Carbon::create($currentYear, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($currentYear, 12, 31)->endOfDay();

        $vendors = VendorDetails::query()
            ->select('id', 'first_name', 'last_name', 'contact_number', 'status')
            ->with([
                'rented' => function ($rentalQuery) use ($yearStart, $yearEnd) {
                    $rentalQuery->select(
                        'id',
                        'vendor_id',
                        'stall_id',
                        'status',
                        'daily_rent',
                        'monthly_rent',
                        'missed_days',
                        'remaining_balance',
                        'next_due_date',
                        'created_at',
                        'updated_at'
                    )->with([
                        'stall' => function ($stallQuery) {
                            $stallQuery->select(
                                'id',
                                'section_id',
                                'stall_number',
                                'status',
                                'is_monthly',
                                'daily_rate',
                                'monthly_rate',
                                'annual_rate'
                            )->with(['section' => function ($sectionQuery) {
                                $sectionQuery->select(
                                    'id',
                                    'name',
                                    'rate_type',
                                    'rate',
                                    'daily_rate',
                                    'monthly_rate'
                                );
                            }]);
                        },
                        'payments' => function ($paymentQuery) use ($yearStart, $yearEnd) {
                            $paymentQuery->select(
                                'id',
                                'rented_id',
                                'payment_date',
                                'status',
                                'amount'
                            )->with('allocations')->whereBetween('payment_date', [$yearStart, $yearEnd]);
                        },
                    ]);
                },
            ])
            ->where(function ($query) {
                $query->where('status', 'active')
                    ->orWhereHas('rented', function ($rentalQuery) {
                        $rentalQuery->where('status', 'unoccupied')
                            ->where('remaining_balance', '>', 0);
                    });
            })
            ->orderBy('first_name')
            ->get();

        $data = $vendors->map(function ($vendor) use ($today, $currentYear) {

            $rentals = $vendor->rented->filter(function ($rental) {
                if (! $rental->stall) {
                    return false;
                }

                if ($rental->status === 'unoccupied') {
                    return (float) ($rental->remaining_balance ?? 0) > 0;
                }

                return $rental->stall->status !== 'vacant';
            });

            $mappedRentals = $rentals->map(function ($rental) use ($today, $currentYear) {

                $dailyRent = (float) ($rental->daily_rent ?? 0);
                $monthlyRent = (float) ($rental->monthly_rent ?? 0);
                $dbMissedDays = (int) ($rental->missed_days ?? 0);

                // Check if stall is monthly
                $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;

                // ✅ Compute missed days: DB value first, else calculate from next_due_date
                if ($dbMissedDays > 0) {
                    $missedDays = $dbMissedDays;
                } elseif ($rental->next_due_date) {
                    $nextDueDate = Carbon::parse($rental->next_due_date);
                    $missedDays = $today->gt($nextDueDate) ? $today->diffInDays($nextDueDate) : 0;
                } else {
                    $missedDays = 0;
                }

                // ✅ Check if paid today
                $paidToday = $this->hasPaymentAppliedToday($rental->payments, $today);

                // ✅ Remaining balance calculation
                $isUnoccupied = $rental->status === 'unoccupied';
                $remainingBalance = ($rental->remaining_balance !== null && $rental->remaining_balance > 0)
                ? (float) $rental->remaining_balance
                : ($missedDays * ($isMonthlyStall ? $monthlyRent : $dailyRent));

                // ✅ Calculate monthly balances for current year
                $monthlyBalances = $isUnoccupied
                    ? []
                    : $this->calculateMonthlyBalancesForRentalOptimized($rental, $currentYear);

                return [
                    'rental_id' => $rental->id,
                    'stall_number' => $rental->stall->stall_number,
                    'section_name' => $rental->stall->section->name ?? 'N/A',
                    'daily_rent' => $isMonthlyStall ? 0 : $dailyRent, // Set daily rent to 0 for monthly stalls
                    'monthly_rent' => $isMonthlyStall ? ($monthlyRent ?: $rental->stall->monthly_rate) : $monthlyRent,
                    'status' => $rental->status,
                    'is_unoccupied' => $isUnoccupied,
                    'missed_days' => $isMonthlyStall && ! $isUnoccupied ? 0 : $missedDays,
                    'remaining_balance' => $remainingBalance,
                    'paid_today' => $isUnoccupied ? false : $paidToday,
                    'next_due_date' => $rental->next_due_date,
                    'monthly_balances' => $monthlyBalances,
                    'is_monthly' => $isMonthlyStall, // Add this flag for frontend
                ];
            });

            $vendorMonthlyBalances = $this->calculateVendorMonthlyBalancesFallback($mappedRentals, $currentYear);

            return [
                'id' => $vendor->id,
                'name' => $vendor->first_name.' '.$vendor->last_name,
                'contact_number' => $vendor->contact_number,
                'status' => $vendor->status,
                'total_stalls' => $mappedRentals->where('is_unoccupied', false)->count(),
                'rentals' => array_values($mappedRentals->toArray()),
                'total_remaining_balance' => $mappedRentals->sum('remaining_balance'),
                'paid_today_count' => $mappedRentals->where('is_unoccupied', false)->where('paid_today', true)->count(),
                'monthly_balances' => $vendorMonthlyBalances,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    private function hasPaymentAppliedToday($payments, Carbon $today): bool
    {
        return $payments
            ->whereBetween('payment_date', [
                $today->copy()->startOfDay(),
                $today->copy()->endOfDay(),
            ])
            ->contains(function ($payment) use ($today) {
                $allocations = $payment->allocations;

                return $allocations->isEmpty()
                    || $allocations->contains(function ($allocation) use ($today) {
                        return (int) $allocation->applied_year === $today->year
                            && (int) $allocation->applied_month === $today->month;
                    });
            });
    }

    /**
     * Get payment history for a specific vendor
     */
    public function getPaymentHistory($vendorId)
    {
        $vendor = VendorDetails::findOrFail($vendorId);
        $payments = Payments::with(['rented.stall.section'])
            ->where(function ($query) use ($vendor) {
                $query->where('vendor_id', $vendor->id)
                    ->orWhereHas('rented', function ($rentalQuery) use ($vendor) {
                        $rentalQuery->where('vendor_id', $vendor->id);
                    });
            })
            ->orderByDesc('payment_date')
            ->get()
            ->map(function ($payment) {
                return [
                    'id' => $payment->id,
                    'payment_date' => $payment->payment_date,
                    'amount' => $payment->amount,
                    'electricity_amount' => $payment->electricity_amount,
                    'payment_type' => $payment->payment_type,
                    'missed_days' => $payment->missed_days,
                    'advance_days' => $payment->advance_days,
                    'status' => $payment->status,
                    'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                    'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                    'daily_rent' => $payment->rented?->daily_rent ?? 0,
                ];
            });

        return response()->json([
            'success' => true,
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->first_name.' '.$vendor->last_name,
                'contact_number' => $vendor->contact_number,
                'email' => $vendor->email,
            ],
            'payments' => $payments,
        ]);
    }

    /**
     * Bulk payment processing for vendor
     */
    public function bulkPayment(Request $request, $vendorId)
    {
        $vendor = VendorDetails::findOrFail($vendorId);

        $request->validate([
            'rental_ids' => 'required|array',
            'rental_ids.*' => 'exists:rented,id',
            'amounts' => 'required|array',
            'amounts.*' => 'required|numeric|min:0|max:99999999.99',
            'electricity_amounts' => 'nullable|array',
            'electricity_amounts.*' => 'nullable|numeric|min:0|max:99999999.99',
            'payment_types' => 'required|array',
            'payment_types.*' => 'required|in:partial,fully paid,advance,daily',
            'advance_days' => 'nullable|array',
            'advance_days.*' => 'nullable|integer|min:0',
            'or_number' => 'required|string|max:50',
            'payment_date' => 'required|date|before_or_equal:today',
        ]);

        $rentalIds = $request->input('rental_ids');
        $amounts = $request->input('amounts');
        $electricityAmounts = array_values($request->input('electricity_amounts') ?? []);
        $paymentTypes = $request->input('payment_types');
        $advanceDays = array_values($request->input('advance_days') ?? []);
        $paymentDate = Carbon::parse($request->input('payment_date'));
        $now = now();
        $orNumber = $request->input('or_number');
        $rentals = Rented::with(['vendor', 'stall', 'payments'])
            ->whereIn('id', $rentalIds)
            ->get()
            ->keyBy('id');
        $results = [];

        if (count($rentalIds) !== count($amounts)
            || count($rentalIds) !== count($paymentTypes)
            || ($electricityAmounts !== [] && count($rentalIds) !== count($electricityAmounts))
            || ($advanceDays !== [] && count($rentalIds) !== count($advanceDays))) {
            return response()->json([
                'success' => false,
                'message' => 'Each selected stall must have matching payment details.',
            ], 422);
        }

        foreach ($rentalIds as $index => $rentalId) {
            $amount = (float) $amounts[$index];
            $electricityAmount = (float) ($electricityAmounts[$index] ?? 0);

            if ($amount + $electricityAmount < 1) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "amounts.{$index}" => 'Rent and electricity must total at least 1.',
                ]);
            }
        }

        foreach ($rentalIds as $index => $rentalId) {
            $amount = $amounts[$index];
            $paymentType = $paymentTypes[$index];
            $frontendAdvanceDays = $advanceDays[$index] ?? null;
            $electricityAmount = $electricityAmounts[$index] ?? 0;
            $rental = $rentals->get($rentalId);

            if (! $rental) {
                abort(404);
            }

            if ($rental->vendor_id !== $vendor->id) {
                $results[] = [
                    'rental_id' => $rentalId,
                    'success' => false,
                    'message' => 'This rental does not belong to the specified vendor.',
                ];

                continue;
            }

            // Check if stall has active advance payment
            if ($rental->status === 'advance' && $rental->next_due_date) {
                $nextDueDate = Carbon::parse($rental->next_due_date);

                // If next due date is after today, advance is still active
                if ($nextDueDate->gt($now)) {
                    $results[] = [
                        'rental_id' => $rentalId,
                        'success' => false,
                        'message' => "This stall has an active advance payment and cannot be paid until {$nextDueDate->toDateString()}. Next due date: {$nextDueDate->toDateString()}.",
                    ];

                    continue;
                }
            }

            // Process payment using frontend advance days if provided
            $result = $this->processPaymentForRental(
                $rental,
                $amount,
                $paymentType,
                $paymentDate,
                $frontendAdvanceDays,
                $orNumber,
                $electricityAmount
            );
            $results[] = $result;
        }

        return response()->json([
            'success' => true,
            'message' => 'Bulk payment processing completed.',
            'results' => $results,
        ]);
    }

    public function storeMultiplePayments(Request $request)
    {
        $request->validate([
            'vendor_id' => 'required|exists:vendor_details,id',
            'rental_ids' => 'required|array|min:1',
            'rental_ids.*' => 'required|integer|distinct',
            'payments' => 'required|array|min:1',
            'payments.*.payment_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'payments.*.or_number' => 'required|string|max:50',
            'payments.*.amount' => 'required|numeric|min:0|max:99999999.99',
            'payments.*.electricity_amount' => 'nullable|numeric|min:0|max:99999999.99',
        ]);

        foreach ($request->input('payments') as $index => $payment) {
            $amount = (float) ($payment['amount'] ?? 0);
            $electricityAmount = (float) ($payment['electricity_amount'] ?? 0);

            if ($amount + $electricityAmount < 1) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "payments.{$index}.amount" => 'Rent and electricity must total at least 1.',
                ]);
            }
        }

        if (! auth()->check()) {
            abort(403, 'You are not authorized to create vendor payments.');
        }

        $vendorId = (int) $request->input('vendor_id');
        $vendor = VendorDetails::findOrFail($vendorId);
        $rentalIds = array_map('intval', $request->input('rental_ids'));
        $rentalsById = $vendor->rented()->whereIn('id', $rentalIds)->get()->keyBy('id');
        $selectedRentals = collect($rentalIds)
            ->map(fn ($rentalId) => $rentalsById->get($rentalId));

        if ($selectedRentals->contains(null) || $selectedRentals->contains(fn ($rental) => $rental->status === 'vacant')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'rental_ids' => 'Select active stalls belonging to this vendor.',
            ]);
        }

        $payments = $request->input('payments');

        $summary = [
            'imported' => 0,
            'skipped_duplicates' => 0,
        ];

        DB::transaction(function () use ($selectedRentals, $vendorId, $payments, &$summary) {
            foreach ($payments as $entry) {
                $paymentDate = trim((string) ($entry['payment_date'] ?? ''));
                $orNumber = trim((string) ($entry['or_number'] ?? ''));
                $amount = (float) ($entry['amount'] ?? 0);
                $electricityAmount = (float) ($entry['electricity_amount'] ?? 0);

                $duplicatePayment = Payments::where('vendor_id', $vendorId)
                    ->whereDate('payment_date', $paymentDate)
                    ->where('amount', number_format($amount, 2, '.', ''))
                    ->where('electricity_amount', number_format($electricityAmount, 2, '.', ''))
                    ->first();

                if ($duplicatePayment) {
                    $summary['skipped_duplicates']++;

                    continue;
                }

                $amountCents = (int) round($amount * 100);
                $baseCents = intdiv($amountCents, $selectedRentals->count());
                $remainingCents = $amountCents % $selectedRentals->count();
                $electricityCents = (int) round($electricityAmount * 100);
                $electricityBaseCents = intdiv($electricityCents, $selectedRentals->count());
                $electricityRemainingCents = $electricityCents % $selectedRentals->count();

                foreach ($selectedRentals->values() as $rentalIndex => $rental) {
                    $allocationCents = $baseCents + ($rentalIndex < $remainingCents ? 1 : 0);
                    $electricityAllocationCents = $electricityBaseCents
                        + ($rentalIndex < $electricityRemainingCents ? 1 : 0);
                    if ($allocationCents <= 0 && $electricityAllocationCents <= 0) {
                        continue;
                    }

                    Payments::create([
                        'rented_id' => $rental->id,
                        'vendor_id' => $vendorId,
                        'payment_type' => 'daily',
                        'amount' => number_format($allocationCents / 100, 2, '.', ''),
                        'electricity_amount' => number_format($electricityAllocationCents / 100, 2, '.', ''),
                        'or_number' => $orNumber,
                        'payment_date' => $paymentDate,
                        'missed_days' => 0,
                        'advance_days' => 0,
                        'status' => 'collected',
                    ]);
                    $summary['imported']++;
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Multiple payments saved successfully.',
            'summary' => $summary,
        ]);
    }

    /**
     * Get market collection report (daily or monthly)
     */
    public function getMarketCollectionReport(Request $request)
    {
        $request->validate([
            'type' => 'required|in:daily,monthly',
            'date' => 'nullable|date',
            'month' => 'nullable|date_format:Y-m',
            'year' => 'nullable|integer|min:2020|max:2030',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        $type = $request->input('type');
        $date = $request->input('date');
        $month = $request->input('month');
        $year = $request->input('year');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        if ($type === 'daily') {
            // If date range is provided, get all payments for that range
            if ($startDate && $endDate) {
                return $this->getDailyReportByDateRange($startDate, $endDate);
            }
            // If month is provided for daily type, get all payments for that month
            elseif ($month) {
                return $this->getDailyReportByMonth($month);
            } else {
                return $this->getDailyReport($date);
            }
        } else {
            // For monthly type, if year is provided, get yearly summary
            if ($year) {
                return $this->getYearlyReport($year);
            } else {
                return $this->getMonthlyReport($month ?: date('Y-m'));
            }
        }
    }

    /**
     * Generate daily collection report by date range
     */
    private function getDailyReportByDateRange($startDate, $endDate)
    {
        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$start, $end])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
            'date_range' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'days_covered' => $start->diffInDays($end) + 1,
            ],
        ];

        return response()->json([
            'success' => true,
            'type' => 'daily_range',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate yearly collection report (monthly totals from Jan to Dec)
     */
    private function getYearlyReport($year)
    {
        $startDate = Carbon::parse($year.'-01-01')->startOfYear();
        $endDate = Carbon::parse($year.'-12-31')->endOfYear();

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$startDate, $endDate])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        // Group by month and calculate totals for each month
        $monthlyTotals = [];
        $monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December'];

        for ($i = 1; $i <= 12; $i++) {
            $monthDate = Carbon::create($year, $i, 1);
            $monthStart = $monthDate->copy()->startOfMonth();
            $monthEnd = $monthDate->copy()->endOfMonth();

            $monthPayments = $payments->filter(function ($payment) use ($monthStart, $monthEnd) {
                $paymentDate = Carbon::parse($payment->payment_date);

                return $paymentDate->between($monthStart, $monthEnd);
            });

            $monthlyTotals[] = [
                'month' => $monthNames[$i - 1],
                'month_number' => $i,
                'total_collections' => $monthPayments->sum('amount'),
                'total_transactions' => $monthPayments->count(),
                'payment_types' => [
                    'daily' => $monthPayments->where('payment_type', 'daily')->count(),
                    'partial' => $monthPayments->where('payment_type', 'partial')->count(),
                    'fully_paid' => $monthPayments->where('payment_type', 'fully paid')->count(),
                    'advance' => $monthPayments->where('payment_type', 'advance')->count(),
                ],
                'total_missed_days' => $monthPayments->sum('missed_days'),
                'total_advance_days' => $monthPayments->sum('advance_days'),
            ];
        }

        // Get all payment details for the year
        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
            'average_monthly_collection' => $payments->sum('amount') / 12,
            'highest_month' => collect($monthlyTotals)->max('total_collections'),
            'lowest_month' => collect($monthlyTotals)->min('total_collections'),
        ];

        return response()->json([
            'success' => true,
            'type' => 'yearly',
            'year' => $year,
            'monthly_totals' => $monthlyTotals,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate daily collection report by month
     */
    private function getDailyReportByMonth($month)
    {
        $monthDate = Carbon::parse($month.'-01');
        $startDate = $monthDate->copy()->startOfMonth();
        $endDate = $monthDate->copy()->endOfMonth();

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$startDate, $endDate])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
        ];

        return response()->json([
            'success' => true,
            'type' => 'daily',
            'month' => $month,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate daily collection report
     */
    private function getDailyReport($date)
    {
        $reportDate = Carbon::parse($date);

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereDate('payment_date', $reportDate)
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
        ];

        return response()->json([
            'success' => true,
            'type' => 'daily',
            'date' => $date,
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }

    /**
     * Generate monthly collection report
     */
    private function getMonthlyReport($month)
    {
        $monthDate = Carbon::parse($month.'-01');
        $startDate = $monthDate->copy()->startOfMonth();
        $endDate = $monthDate->copy()->endOfMonth();

        $payments = Payments::with([
            'rented.stall.section',
            'vendor',
        ])
            ->whereBetween('payment_date', [$startDate, $endDate])
            ->where('status', 'collected')
            ->orderBy('payment_date', 'desc')
            ->get();

        $reportData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date,
                'vendor_name' => $payment->vendor->first_name.' '.$payment->vendor->last_name,
                'vendor_contact' => $payment->vendor->contact_number,
                'stall_number' => $payment->rented?->stall?->stall_number ?? 'N/A',
                'section_name' => $payment->rented?->stall?->section?->name ?? 'N/A',
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'missed_days' => $payment->missed_days,
                'advance_days' => $payment->advance_days,
                'daily_rent' => $payment->rented?->daily_rent ?? 0,
                'monthly_rent' => $payment->rented?->monthly_rent ?? 0,
            ];
        });

        // Group by day for daily breakdown in monthly report
        $dailyBreakdown = $payments->groupBy(function ($payment) {
            return Carbon::parse($payment->payment_date)->format('Y-m-d');
        })->map(function ($dayPayments, $date) {
            return [
                'date' => $date,
                'total_collections' => $dayPayments->sum('amount'),
                'total_transactions' => $dayPayments->count(),
                'payment_types' => [
                    'daily' => $dayPayments->where('payment_type', 'daily')->count(),
                    'partial' => $dayPayments->where('payment_type', 'partial')->count(),
                    'fully_paid' => $dayPayments->where('payment_type', 'fully paid')->count(),
                    'advance' => $dayPayments->where('payment_type', 'advance')->count(),
                ],
            ];
        })->sortBy('date')->values();

        $summary = [
            'total_collections' => $payments->sum('amount'),
            'total_transactions' => $payments->count(),
            'daily_payments' => $payments->where('payment_type', 'daily')->count(),
            'partial_payments' => $payments->where('payment_type', 'partial')->count(),
            'fully_paid_payments' => $payments->where('payment_type', 'fully paid')->count(),
            'advance_payments' => $payments->where('payment_type', 'advance')->count(),
            'unapplied_payments' => $payments->where('payment_type', 'unapplied')->count(),
            'total_missed_days_covered' => $payments->sum('missed_days'),
            'total_advance_days' => $payments->sum('advance_days'),
            'average_daily_collection' => $payments->sum('amount') / $monthDate->daysInMonth,
        ];

        return response()->json([
            'success' => true,
            'type' => 'monthly',
            'month' => $month,
            'data' => $reportData,
            'daily_breakdown' => $dailyBreakdown,
            'summary' => $summary,
        ]);
    }

    /**
     * Process payment for a single rental (extracted from payMissedForRented)
     */
    public function processMobilePaymentForRental($rental, $amount, $paymentType, $paymentDate, $frontendAdvanceDays = null, $orNumber = null)
    {
        return $this->processPaymentForRental(
            $rental,
            $amount,
            $paymentType,
            $paymentDate,
            $frontendAdvanceDays,
            $orNumber
        );
    }

    private function processPaymentForRental($rental, $amount, $paymentType, $paymentDate, $frontendAdvanceDays = null, $orNumber = null, $electricityAmount = 0)
    {
        // Check if rental is unoccupied before processing payment
        if ($rental->status === 'unoccupied') {
            return [
                'rental_id' => $rental->id,
                'success' => false,
                'message' => 'Cannot process payment for unoccupied rental.',
            ];
        }

        if ((float) $amount <= 0 && (float) $electricityAmount > 0) {
            $payment = Payments::create([
                'rented_id' => $rental->id,
                'vendor_id' => $rental->vendor_id,
                'payment_type' => $paymentType,
                'amount' => 0,
                'electricity_amount' => $electricityAmount,
                'or_number' => $orNumber,
                'payment_date' => $paymentDate,
                'missed_days' => 0,
                'advance_days' => 0,
                'status' => 'collected',
            ]);

            return [
                'rental_id' => $rental->id,
                'success' => true,
                'message' => 'Electricity payment recorded successfully.',
                'payment' => $payment,
                'amount' => 0,
                'electricity_amount' => $electricityAmount,
                'or_number' => $orNumber,
                'missed_days_paid' => 0,
                'remaining_balance' => $rental->remaining_balance,
                'advance_days' => 0,
                'advance_until' => null,
            ];
        }

        // Check if stall is monthly
        $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;

        $missedDays = (int) ($rental->missed_days ?? 0);
        $dailyRent = (float) ($rental->daily_rent ?? 0);
        $monthlyRent = (float) ($rental->monthly_rent ?? 0);
        if ($monthlyRent <= 0) {
            $monthlyRent = (float) ($rental->stall->monthly_rate ?? 0);
        }

        // For monthly stalls, daily rent should be 0 and we use monthly rent
        if ($isMonthlyStall) {
            $dailyRent = 0;
            $missedDays = 0; // Monthly stalls don't have missed days
        }

        if ($dailyRent <= 0 && ! $isMonthlyStall) {
            return [
                'rental_id' => $rental->id,
                'success' => false,
                'message' => 'Invalid daily rent for this rental.',
            ];
        }

        if ($isMonthlyStall && $monthlyRent <= 0) {
            return [
                'rental_id' => $rental->id,
                'success' => false,
                'message' => 'Invalid monthly rent for this monthly stall.',
            ];
        }

        $totalMissedAmount = $missedDays * $dailyRent;
        $effectiveRemaining = $rental->remaining_balance ?? $totalMissedAmount;

        $advanceDays = 0;
        $advanceUntil = null;
        $missedDaysPaid = 0;
        $missedDaysAfter = $missedDays;
        $reopened = false;

        if ($isMonthlyStall) {
            // Monthly stall logic - always treat as monthly payment
            $paymentType = 'monthly';
            $rental->last_payment_date = $paymentDate;

            // Set next due date to same day next month
            $nextDueDate = $paymentDate->copy()->addMonth();
            $rental->next_due_date = $nextDueDate->toDateString();
            $rental->status = 'occupied';

            // For monthly stalls, there's no missed days concept
            $missedDaysPaid = 0;
            $missedDaysAfter = 0;
            $rental->missed_days = 0;
            $rental->remaining_balance = 0;

        } elseif ($paymentType === 'daily') {
            // Daily payment - just record payment for today, don't deduct missed days
            $missedDaysPaid = 0;
            $missedDaysAfter = $missedDays; // Keep missed days unchanged
            $rental->last_payment_date = $paymentDate;
            $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
            $rental->status = 'occupied';
        } elseif ($paymentType === 'partial') {
            // Partial payment - allow any amount
            $daysPaid = (int) floor($amount / $dailyRent);
            if ($daysPaid < 0) {
                $daysPaid = 0;
            }

            $daysPaid = min($daysPaid, $missedDays);
            $missedDaysPaid = $daysPaid;
            $missedDaysAfter = $missedDays - $daysPaid;

            // Calculate remaining balance after partial payment
            $remainingBalance = max(0, $effectiveRemaining - $amount);
            $rental->remaining_balance = $remainingBalance;

            // If no missed days left to pay, set status to occupied
            if ($missedDaysAfter <= 0) {
                $rental->status = 'occupied';
                $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
            } else {
                $rental->status = 'partial';
            }

            $rental->last_payment_date = $paymentDate;
        } elseif ($paymentType === 'fully paid') {
            // Fully paid - covers all missed days + today (if not already paid)
            $missedDaysPaid = $missedDays;
            $missedDaysAfter = 0;
            $reopened = true;
            $rental->status = 'fully paid';
            $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
        } else {
            // Determine if today's rent is already covered
            $todayDue = 0;

            if (! $rental->last_payment_date ||
                $rental->last_payment_date->toDateString() !== $paymentDate->toDateString()) {
                $todayDue = $dailyRent;
            }

            $totalRequired = $effectiveRemaining + $todayDue;

            if ($amount < $totalRequired) {
                // Not enough to cover balance + today
                $daysPaid = (int) floor(($amount - $effectiveRemaining) / $dailyRent);
                $daysPaid = max(0, $daysPaid);
            }

            $missedDaysPaid = $missedDays;
            $missedDaysAfter = 0;

            // Use frontend advance days if provided, otherwise calculate
            if ($frontendAdvanceDays !== null && $paymentType === 'advance') {
                $advanceDays = (int) $frontendAdvanceDays;
            } else {
                $extraAmount = $amount - $totalRequired;
                if ($extraAmount > 0) {
                    $extraDays = (int) floor($extraAmount / $dailyRent);
                    if ($extraDays > 0) {
                        $advanceDays = $extraDays;
                    }
                }
            }

            if ($advanceDays > 0) {
                $paymentType = 'advance';
                $advanceUntil = $paymentDate->copy()->addDays($advanceDays)->toDateString();
                $rental->status = 'advance';
                $rental->next_due_date = $advanceUntil;
            } else {
                $rental->status = 'fully paid';
                $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
            }
        }

        // Create payment record
        $payment = Payments::create([
            'rented_id' => $rental->id,
            'vendor_id' => $rental->vendor_id,
            'payment_type' => $paymentType,
            'amount' => $amount,
            'electricity_amount' => $electricityAmount,
            'or_number' => $orNumber,
            'payment_date' => $paymentDate,
            'missed_days' => $missedDaysPaid,
            'advance_days' => $advanceDays,
            'status' => 'collected',
        ]);

        // Update rental
        $rental->missed_days = $missedDaysAfter;
        $rental->remaining_balance = $missedDaysAfter * $dailyRent;
        $rental->last_payment_date = $paymentDate;

        if ($missedDaysAfter === 0 && ! $advanceDays && ! $isMonthlyStall) {
            $rental->next_due_date = $paymentDate->copy()->addDay()->toDateString();
        }

        $rental->save();

        // Update stall status if needed
        $stall = $rental->stall;
        if ($reopened && in_array($stall->status, ['missed', 'temp_closed'])) {
            $stall->status = 'occupied';
            $stall->save();
        }

        return [
            'rental_id' => $rental->id,
            'success' => true,
            'message' => 'Payment processed successfully.',
            'payment' => $payment,
            'amount' => $amount,
            'or_number' => $orNumber,
            'missed_days_paid' => $missedDaysPaid,
            'remaining_balance' => $rental->remaining_balance,
            'advance_days' => $advanceDays,
            'advance_until' => $advanceUntil,
        ];
    }

    /**
     * Calculate monthly balances for a specific rental using pre-fetched historical rates (OPTIMIZED VERSION)
     */
    private function getAmountAppliedToMonth($payment, $year, $month): float
    {
        if ($payment->payment_type === 'unapplied') {
            return 0.0;
        }

        $allocations = $payment->allocations;
        if ($allocations->isNotEmpty()) {
            return (float) $allocations
                ->where('applied_year', (int) $year)
                ->where('applied_month', (int) $month)
                ->sum('amount');
        }

        $paymentDate = Carbon::parse($payment->payment_date);

        return $paymentDate->year === (int) $year && $paymentDate->month === (int) $month
            ? (float) $payment->amount
            : 0.0;
    }

    private function calculateMonthlyBalancesForRentalOptimized($rental, $year)
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $monthlyBalances = [];

        // Check for leap year and adjust February days
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        $paymentsByMonth = collect();
        foreach ($rental->payments->whereIn('status', ['paid', 'collected']) as $payment) {
            if ($payment->payment_type === 'unapplied') {
                continue;
            }

            $allocations = $payment->allocations;
            if ($allocations->isNotEmpty()) {
                foreach ($allocations->where('applied_year', $year) as $allocation) {
                    $monthIndex = (int) $allocation->applied_month - 1;
                    $paymentsByMonth[$monthIndex] = ($paymentsByMonth[$monthIndex] ?? collect())->push((object) [
                        'payment_id' => $payment->id,
                        'amount' => (float) $allocation->amount,
                    ]);
                }

                continue;
            }

            $paymentDate = Carbon::parse($payment->payment_date);
            if ($paymentDate->year === (int) $year) {
                $monthIndex = $paymentDate->month - 1;
                $paymentsByMonth[$monthIndex] = ($paymentsByMonth[$monthIndex] ?? collect())->push((object) [
                    'payment_id' => $payment->id,
                    'amount' => (float) $payment->amount,
                ]);
            }
        }

        $paymentIdsByMonth = $paymentsByMonth->map(function ($monthPayments) {
            return $monthPayments->first()->payment_id;
        });

        // Group by month for backward compatibility
        foreach ($months as $index => $month) {
            $targetMonth = $index + 1;

            // Calculate monthly rate using pre-fetched historical rates
            $monthlyRate = $this->calculateMonthlyRateForRentalInMonthOptimized($rental, $year, $targetMonth, $daysInMonths[$index]);

            $monthPayments = $paymentsByMonth->get($index, collect());

            $monthlyPayment = $monthPayments->sum('amount');

            // Calculate deposit (excess payment) - same logic as VendorAnalysisController
            $deposit = $monthlyPayment > $monthlyRate ? $monthlyPayment - $monthlyRate : 0;

            // If there's a deposit, the balance should be 0, otherwise calculate normally
            $balance = $deposit > 0 ? 0 : $monthlyRate - $monthlyPayment;

            // Format to 2 decimal places and handle negative zero
            $formattedPayment = number_format($monthlyPayment, 2, '.', '');
            $formattedMonthlyRate = number_format($monthlyRate, 2, '.', '');
            $formattedBalance = number_format($balance, 2, '.', '');
            $formattedDeposit = number_format($deposit, 2, '.', '');

            // Convert -0.00 to 0.00
            if (abs($formattedBalance) < 0.01) {
                $formattedBalance = '0.00';
            }

            $monthlyBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) $formattedMonthlyRate,
                'payment' => (float) $formattedPayment,
                'balance' => (float) $formattedBalance,
                'deposit' => (float) $formattedDeposit,
                'payment_id' => $paymentIdsByMonth[$index] ?? null,
            ];
        }

        return $monthlyBalances;
    }

    /**
     * Calculate monthly rent from the rates effective on each active day.
     */
    private function calculateMonthlyRateForRentalInMonthOptimized($rental, $targetYear, $targetMonth, $daysInMonth)
    {
        $rentalStart = $rental->created_at->copy()->startOfDay();
        $monthStart = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, 1)->startOfDay();
        $monthEnd = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $daysInMonth)->endOfDay();
        $rentalEnd = null;
        if ($rental->status === 'unoccupied' && $rental->updated_at) {
            $rentalEnd = $rental->updated_at->copy()->endOfDay();
        }

        if ($rentalStart->greaterThan($monthEnd) ||
            ($rentalEnd && $rentalEnd->lessThan($monthStart))) {
            return 0;
        }
        $monthlyRate = 0;
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $currentDay = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $day)->startOfDay();
            if ($currentDay->lessThan($rentalStart) || ($rentalEnd && $currentDay->greaterThan($rentalEnd))) {
                continue;
            }

            $monthlyRate += $this->rateHistoryService->getDailyRentForRentalDate($rental, $currentDay);
        }

        return $monthlyRate;
    }

    private function calculateMonthlyBalancesForRental($rental, $year)
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $monthlyBalances = [];

        // Check for leap year and adjust February days
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        // Check if stall is monthly
        $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;

        // Get all individual payments for this rental in the current year
        $individualPayments = $rental->payments
            ->where('status', 'collected')
            ->filter(function ($payment) use ($year) {
                return \Carbon\Carbon::parse($payment->payment_date)->year == $year;
            })
            ->map(function ($payment) use ($rental, $daysInMonths) {
                // Calculate monthly rate using the same logic as VendorAnalysisController
                $paymentDate = \Carbon\Carbon::parse($payment->payment_date);
                $targetMonth = $paymentDate->month;
                $targetYear = $paymentDate->year;

                $monthlyRate = $this->calculateMonthlyRateForRentalInMonth($rental, $targetYear, $targetMonth, $daysInMonths[$targetMonth - 1]);

                $deposit = max(0, $payment->amount - $monthlyRate);

                return [
                    'payment_id' => $payment->id,
                    'or_number' => $payment->or_number,
                    'payment_date' => $payment->payment_date,
                    'amount' => $payment->amount,
                    'monthly_rate' => (float) number_format($monthlyRate, 2, '.', ''),
                    'deposit' => (float) number_format($deposit, 2, '.', ''),
                    'month' => $paymentDate->format('M'),
                    'month_index' => $targetMonth - 1,
                ];
            })
            ->values();

        // Check which months have deposits based on total payments vs monthly rate
        $monthsWithDeposits = [];
        foreach ($months as $index => $month) {
            $targetMonth = $index + 1;

            // Calculate monthly rate using day-by-day approach
            $monthlyRate = $this->calculateMonthlyRateForRentalInMonth($rental, $year, $targetMonth, $daysInMonths[$index]);

            // Get total payments for this month
            $monthPayments = $rental->payments
                ->where('status', 'collected')
                ->filter(function ($payment) use ($year, $targetMonth) {
                    $paymentDate = \Carbon\Carbon::parse($payment->payment_date);

                    return $paymentDate->year == $year && $paymentDate->month == $targetMonth;
                });

            $totalMonthlyPayment = $monthPayments->sum('amount');
            $monthDeposit = max(0, $totalMonthlyPayment - $monthlyRate);

            if ($monthDeposit > 0) {
                $monthsWithDeposits[] = $index;
            }
        }

        // Group by month for backward compatibility
        foreach ($months as $index => $month) {
            $targetMonth = $index + 1;

            // Calculate monthly rate using day-by-day approach
            $monthlyRate = $this->calculateMonthlyRateForRentalInMonth($rental, $year, $targetMonth, $daysInMonths[$index]);

            // Get total payments for this month
            $monthPayments = $rental->payments
                ->where('status', 'collected')
                ->filter(function ($payment) use ($year, $targetMonth) {
                    $paymentDate = \Carbon\Carbon::parse($payment->payment_date);

                    return $paymentDate->year == $year && $paymentDate->month == $targetMonth;
                });

            $monthlyPayment = $monthPayments->sum('amount');

            // Calculate deposit (excess payment) - same logic as VendorAnalysisController
            $deposit = $monthlyPayment > $monthlyRate ? $monthlyPayment - $monthlyRate : 0;

            // If there's a deposit, the balance should be 0, otherwise calculate normally
            $balance = $deposit > 0 ? 0 : $monthlyRate - $monthlyPayment;

            // Format to 2 decimal places and handle negative zero
            $formattedPayment = number_format($monthlyPayment, 2, '.', '');
            $formattedMonthlyRate = number_format($monthlyRate, 2, '.', '');
            $formattedBalance = number_format($balance, 2, '.', '');
            $formattedDeposit = number_format($deposit, 2, '.', '');

            // Convert -0.00 to 0.00
            if (abs($formattedBalance) < 0.01) {
                $formattedBalance = '0.00';
            }

            $monthlyBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) $formattedMonthlyRate,
                'payment' => (float) $formattedPayment,
                'balance' => (float) $formattedBalance,
                'deposit' => (float) $formattedDeposit,
                'payment_id' => null, // No single payment_id for monthly summary
                'or_number' => null,
                'payment_date' => null,
                'has_deposit' => in_array($index, $monthsWithDeposits), // Flag if month has any deposits
                'individual_payments' => in_array($index, $monthsWithDeposits) ?
                    $individualPayments->filter(function ($payment) use ($index) {
                        return $payment['month_index'] == $index;
                    })->values() : [], // Include all payments for months with deposits
            ];
        }

        return $monthlyBalances;
    }

    /**
     * Calculate monthly rate for a rental in a specific month using day-by-day approach (same as VendorAnalysisController)
     */
    private function calculateMonthlyRateForRentalInMonth($rental, $targetYear, $targetMonth, $daysInMonth)
    {
        $rentalStart = $rental->created_at->copy()->startOfDay();
        $monthStart = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, 1)->startOfDay();
        $monthEnd = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $daysInMonth)->endOfDay();
        $rentalEnd = null;
        if ($rental->status === 'unoccupied' && $rental->updated_at) {
            $rentalEnd = $rental->updated_at->copy()->endOfDay();
        }

        if ($rentalStart->greaterThan($monthEnd) ||
            ($rentalEnd && $rentalEnd->lessThan($monthStart))) {
            return 0;
        }

        $monthlyRate = 0;
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $currentDay = \Carbon\Carbon::createFromDate($targetYear, $targetMonth, $day)->startOfDay();
            if ($currentDay->lessThan($rentalStart) || ($rentalEnd && $currentDay->greaterThan($rentalEnd))) {
                continue;
            }

            $monthlyRate += $this->rateHistoryService->getDailyRentForRentalDate($rental, $currentDay);
        }

        return $monthlyRate;
    }

    /**
     * Get the number of days in a specific month (handles leap years)
     */
    private function getDaysInMonth($year, $monthIndex)
    {
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        return $daysInMonths[$monthIndex];
    }

    public function getPriorYearBalances(Request $request, $vendorId)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:1900|max:'.(now()->year - 1),
        ]);
        $year = (int) $validated['year'];

        $vendor = VendorDetails::with([
            'rented' => function ($rentalQuery) {
                $rentalQuery->with(['stall.section', 'payments.allocations'])->orderBy('id');
            },
        ])->findOrFail($vendorId);

        $rentalDetails = [];
        $monthTotals = array_fill(0, 12, [
            'monthly_rate' => 0.0,
            'payment' => 0.0,
            'balance' => 0.0,
        ]);

        foreach ($vendor->rented as $rental) {
            if (! $rental->stall) {
                continue;
            }

            $rentalMonthlyBalances = $this->calculateMonthlyBalancesForRentalOptimized($rental, $year);
            $rentalTotalBalance = 0.0;
            foreach ($rentalMonthlyBalances as $monthIndex => $monthBalance) {
                $monthTotals[$monthIndex]['monthly_rate'] += (float) $monthBalance['monthly_rate'];
                $monthTotals[$monthIndex]['payment'] += (float) $monthBalance['payment'];
                $monthBalanceAmount = max(0, (float) $monthBalance['balance']);
                $monthTotals[$monthIndex]['balance'] += $monthBalanceAmount;
                $rentalTotalBalance += $monthBalanceAmount;
            }

            $rentalDetails[] = [
                'rental_id' => $rental->id,
                'stall_number' => $rental->stall->stall_number,
                'section_name' => $rental->stall->section?->name ?? 'N/A',
                'status' => $rental->status,
                'monthly_balances' => $rentalMonthlyBalances,
                'total_balance' => round($rentalTotalBalance, 2),
            ];
        }

        $months = array_map(function ($monthIndex, $totals) {
            return [
                'month_index' => $monthIndex,
                'month' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][$monthIndex],
                'monthly_rate' => round($totals['monthly_rate'], 2),
                'payment' => round($totals['payment'], 2),
                'balance' => round($totals['balance'], 2),
            ];
        }, array_keys($monthTotals), array_values($monthTotals));

        return response()->json([
            'success' => true,
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->first_name.' '.$vendor->last_name,
            ],
            'year' => $year,
            'months' => $months,
            'total_balance' => round(array_sum(array_column($months, 'balance')), 2),
            'rentals' => $rentalDetails,
        ]);
    }

    public function storePriorYearPayment(Request $request, $vendorId)
    {
        $validated = $request->validate([
            'applied_year' => 'required|integer|min:1900',
            'rental_ids' => 'required|array|min:1',
            'rental_ids.*' => 'required|integer|distinct',
            'or_number' => 'required|string|max:50',
            'payment_date' => 'required|date|before_or_equal:today',
            'amount' => 'required|numeric|min:0.01|max:99999999.99',
        ]);

        $paymentDate = Carbon::parse($validated['payment_date']);
        $appliedYear = (int) $validated['applied_year'];
        if ($appliedYear >= $paymentDate->year) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'applied_year' => 'Choose a balance year earlier than the payment date year.',
            ]);
        }

        $monthIndexes = range(0, 11);
        $amountCents = (int) round((float) $validated['amount'] * 100);
        $rentalIds = array_map('intval', $validated['rental_ids']);

        $paymentResult = DB::transaction(function () use ($vendorId, $validated, $paymentDate, $appliedYear, $monthIndexes, $amountCents, $rentalIds) {
            $vendor = VendorDetails::findOrFail($vendorId);
            $rentals = Rented::with(['stall.section', 'payments.allocations'])
                ->where('vendor_id', $vendor->id)
                ->whereIn('id', $rentalIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($rentals->count() !== count($rentalIds) || $rentals->contains(fn ($rental) => ! $rental->stall)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'rental_ids' => 'Select stalls belonging to this vendor.',
                ]);
            }

            $balancesByRental = [];
            $totalBalanceCents = 0;
            foreach ($rentals as $rental) {
                $monthlyBalances = $this->calculateMonthlyBalancesForRentalOptimized($rental, $appliedYear);
                $balancesByRental[$rental->id] = $monthlyBalances;
                foreach ($monthIndexes as $monthIndex) {
                    $totalBalanceCents += (int) round(
                        max(0, (float) $monthlyBalances[$monthIndex]['balance']) * 100
                    );
                }
            }

            if ($totalBalanceCents === 0) {
                Payments::create([
                    'rented_id' => $rentals->count() === 1 ? $rentals->first()->id : null,
                    'vendor_id' => $vendor->id,
                    'payment_type' => 'unapplied',
                    'amount' => number_format($amountCents / 100, 2, '.', ''),
                    'electricity_amount' => 0,
                    'or_number' => trim($validated['or_number']),
                    'payment_date' => $paymentDate->toDateString(),
                    'missed_days' => 0,
                    'advance_days' => 0,
                    'status' => 'collected',
                ]);

                return [
                    'unapplied' => true,
                    'allocations' => [],
                    'stall_numbers' => $rentals->map(fn ($rental) => $rental->stall->stall_number)->values()->all(),
                ];
            }

            if ($amountCents > $totalBalanceCents) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'amount' => 'The payment cannot exceed the selected stalls’ past-year balance.',
                ]);
            }

            $remainingCents = $amountCents;
            $allocationsByRental = [];
            foreach ($monthIndexes as $monthIndex) {
                if ($remainingCents <= 0) {
                    break;
                }

                foreach ($rentals as $rental) {
                    if ($remainingCents <= 0) {
                        break;
                    }

                    $balanceCents = (int) round(
                        max(0, (float) $balancesByRental[$rental->id][$monthIndex]['balance']) * 100
                    );
                    $allocatedCents = min($remainingCents, $balanceCents);
                    if ($allocatedCents > 0) {
                        $allocationsByRental[$rental->id][$monthIndex] = $allocatedCents;
                        $remainingCents -= $allocatedCents;
                    }
                }
            }

            if ($remainingCents > 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'amount' => 'The payment exceeds the outstanding balance for the selected stalls.',
                ]);
            }

            $savedAllocations = [];
            foreach ($allocationsByRental as $rentalId => $monthAllocations) {
                $rental = $rentals->firstWhere('id', $rentalId);
                $payment = Payments::create([
                    'rented_id' => $rental->id,
                    'vendor_id' => $vendor->id,
                    'payment_type' => 'partial',
                    'amount' => number_format(array_sum($monthAllocations) / 100, 2, '.', ''),
                    'electricity_amount' => 0,
                    'or_number' => trim($validated['or_number']),
                    'payment_date' => $paymentDate->toDateString(),
                    'missed_days' => 0,
                    'advance_days' => 0,
                    'status' => 'collected',
                ]);

                foreach ($monthAllocations as $monthIndex => $allocatedCents) {
                    $payment->allocations()->create([
                        'applied_year' => $appliedYear,
                        'applied_month' => $monthIndex + 1,
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ]);

                    $savedAllocations[] = [
                        'stall_number' => $rental->stall->stall_number,
                        'month' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][$monthIndex],
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ];
                }
            }

            return [
                'unapplied' => false,
                'allocations' => $savedAllocations,
                'stall_numbers' => $rentals->map(fn ($rental) => $rental->stall->stall_number)->values()->all(),
            ];
        });

        return response()->json([
            'success' => true,
            'message' => $paymentResult['unapplied']
                ? 'Payment recorded as an unallocated collection because no past-year balance was due.'
                : 'Past-year payment recorded successfully.',
            'payment_year' => $paymentDate->year,
            'applied_year' => $appliedYear,
            'amount' => number_format($amountCents / 100, 2, '.', ''),
            'unapplied' => $paymentResult['unapplied'],
            'stall_numbers' => $paymentResult['stall_numbers'],
            'allocations' => $paymentResult['allocations'],
        ]);
    }

    /**
     * Calculate aggregate monthly balances for all vendor rentals (same as VendorAnalysisController)
     */
    private function calculateVendorMonthlyBalances($mappedRentals, $year, $vendorId = null)
    {
        if (! $vendorId) {
            foreach ($mappedRentals as $rental) {
                if (isset($rental['rental_id'])) {
                    $rentalModel = \App\Models\Rented::find($rental['rental_id']);
                    if ($rentalModel) {
                        $vendorId = $rentalModel->vendor_id;
                        break;
                    }
                }
            }
        }

        if (! $vendorId) {
            // Fallback to original logic if vendor ID not found
            return $this->calculateVendorMonthlyBalancesFallback($mappedRentals, $year);
        }

        // Use the exact same logic as VendorAnalysisController
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        // Get monthly payments using the same method as VendorAnalysisController
        $monthlyPayments = $this->getMonthlyPaymentsForVendor($vendorId, $year);

        // Get all rented stalls for this vendor (same as VendorAnalysisController)
        $rentedStalls = \App\Models\Rented::with(['stall.section'])
            ->where('vendor_id', $vendorId)
            ->where(function ($query) use ($year) {
                $query->whereIn('status', ['active', 'occupied', 'advance', 'temp_closed', 'partial', 'fully paid'])
                    ->orWhere(function ($subQuery) use ($year) {
                        $subQuery->where('status', 'unoccupied')
                            ->whereYear('created_at', '<=', $year)
                            ->where(function ($dateQuery) use ($year) {
                                $dateQuery->whereYear('created_at', $year)
                                    ->orWhereYear('updated_at', $year);
                            });
                    });
            })
            ->get();

        $vendorBalances = [];

        // Check for leap year and adjust February days
        $isLeapYear = ($year % 4 == 0 && ($year % 100 != 0 || $year % 400 == 0));
        $daysInMonths = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        foreach ($months as $index => $month) {
            $payment = $monthlyPayments[$index] ?? 0;

            // Use the same historical daily-rate calculation as Vendor Analysis.
            $targetMonth = $index + 1;
            $monthlyRateForMonth = 0;
            foreach ($rentedStalls as $rental) {
                $monthlyRateForMonth += $this->calculateMonthlyRateForRentalInMonthOptimized(
                    $rental,
                    $year,
                    $targetMonth,
                    $daysInMonths[$index]
                );
            }

            // Calculate deposit (exact same as VendorAnalysisController)
            $deposit = $payment > $monthlyRateForMonth ? $payment - $monthlyRateForMonth : 0;

            // If there's a deposit, balance should be 0, otherwise calculate normally
            $balance = $deposit > 0 ? 0 : $monthlyRateForMonth - $payment;

            // Format to 2 decimal places and handle negative zero
            $formattedPayment = number_format($payment, 2, '.', '');
            $formattedMonthlyRate = number_format($monthlyRateForMonth, 2, '.', '');
            $formattedBalance = number_format($balance, 2, '.', '');
            $formattedDeposit = number_format($deposit, 2, '.', '');

            // Convert -0.00 to 0.00
            if (abs($formattedBalance) < 0.01) {
                $formattedBalance = '0.00';
            }

            $vendorBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) $formattedMonthlyRate,
                'payment' => (float) $formattedPayment,
                'balance' => (float) $formattedBalance,
                'deposit' => (float) $formattedDeposit,
            ];
        }

        return $vendorBalances;
    }

    /**
     * Get monthly payments for vendor (same as VendorAnalysisController)
     */
    private function getMonthlyPaymentsForVendor($vendorId, $year = null)
    {
        $targetYear = $year ?? now()->year;

        $payments = \App\Models\Payments::where('vendor_id', $vendorId)
            ->whereIn('status', ['paid', 'collected'])
            ->where('payment_type', '!=', 'unapplied')
            ->where(function ($query) use ($targetYear) {
                $query->whereYear('payment_date', $targetYear)
                    ->orWhereHas('allocations', function ($allocationQuery) use ($targetYear) {
                        $allocationQuery->where('applied_year', $targetYear);
                    });
            })
            ->with('allocations')
            ->get()
            ->flatMap(function ($payment) use ($targetYear) {
                if ($payment->allocations->isNotEmpty()) {
                    return $payment->allocations
                        ->where('applied_year', $targetYear)
                        ->map(fn ($allocation) => [
                            'month_index' => (int) $allocation->applied_month - 1,
                            'amount' => (float) $allocation->amount,
                        ]);
                }

                if ($payment->payment_date->year === (int) $targetYear) {
                    return [[
                        'month_index' => $payment->payment_date->format('n') - 1,
                        'amount' => (float) $payment->amount,
                    ]];
                }

                return [];
            })
            ->groupBy('month_index');

        $monthlyPayments = [];
        for ($i = 0; $i < 12; $i++) {
            $monthlyPayments[$i] = $payments->get($i, collect())->sum('amount');
        }

        return $monthlyPayments;
    }

    /**
     * Fallback method for vendor monthly balances calculation
     */
    private function calculateVendorMonthlyBalancesFallback($mappedRentals, $year)
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $vendorBalances = [];

        // Initialize array to hold totals
        $monthlyTotals = array_fill_keys($months, [
            'monthly_rate' => 0,
            'payment' => 0,
            'balance' => 0,
            'deposit' => 0,
        ]);

        // Sum up all rental data for each month
        foreach ($mappedRentals as $rental) {
            if (isset($rental['monthly_balances'])) {
                foreach ($rental['monthly_balances'] as $monthBalance) {
                    $month = $monthBalance['month'];
                    $monthlyTotals[$month]['monthly_rate'] += $monthBalance['monthly_rate'];
                    $monthlyTotals[$month]['payment'] += $monthBalance['payment'];
                    $monthlyTotals[$month]['balance'] += $monthBalance['balance'];
                    $monthlyTotals[$month]['deposit'] += $monthBalance['deposit'];
                }
            }
        }

        // Keep each stall's deposit separate; section totals are sums of their stalls.
        foreach ($months as $month) {
            $totalPayment = $monthlyTotals[$month]['payment'];
            $totalMonthlyRate = $monthlyTotals[$month]['monthly_rate'];
            $deposit = $monthlyTotals[$month]['deposit'];
            $balance = $monthlyTotals[$month]['balance'];

            $vendorBalances[] = [
                'month' => $month,
                'monthly_rate' => (float) number_format($totalMonthlyRate, 2, '.', ''),
                'payment' => (float) number_format($totalPayment, 2, '.', ''),
                'balance' => (float) number_format($balance, 2, '.', ''),
                'deposit' => (float) number_format($deposit, 2, '.', ''),
            ];
        }

        return $vendorBalances;
    }

    /**
     * Process payment for selected months
     */
    public function processSelectedMonthsPayment(Request $request, $vendorId)
    {
        $validated = $request->validate([
            'applied_year' => ['required', 'integer', 'between:1900,2100'],
            'selected_months' => ['required', 'array', 'min:1'],
            'selected_months.*' => ['required', 'integer', 'min:0', 'max:11', 'distinct'],
            'rental_ids' => ['required', 'array', 'min:1'],
            'rental_ids.*' => ['required', 'integer', 'distinct', 'exists:rented,id'],
            'or_number' => ['required', 'string', 'max:50', 'unique:payments,or_number'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'custom_amount' => ['nullable', 'numeric', 'min:0.01', 'max:99999999.99'],
        ]);

        $vendor = VendorDetails::findOrFail($vendorId);
        $appliedYear = (int) $validated['applied_year'];
        $selectedMonths = collect($validated['selected_months'])
            ->map(fn ($monthIndex) => (int) $monthIndex)
            ->sort()
            ->values()
            ->all();
        $rentalIds = array_map('intval', $validated['rental_ids']);
        $paymentDate = Carbon::parse($validated['payment_date']);
        $orNumber = trim($validated['or_number']);
        $customAmount = $validated['custom_amount'] ?? null;

        $paymentResult = DB::transaction(function () use (
            $vendor,
            $appliedYear,
            $selectedMonths,
            $rentalIds,
            $paymentDate,
            $orNumber,
            $customAmount
        ) {
            $rentals = Rented::with(['stall.section', 'payments.allocations'])
                ->where('vendor_id', $vendor->id)
                ->whereIn('id', $rentalIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $rentals->count() !== count($rentalIds)
                || $rentals->contains(fn ($rental) => ! $rental->stall || $rental->status === 'unoccupied')
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'rental_ids' => 'Select occupied stalls belonging to this vendor.',
                ]);
            }

            $balancesByRental = [];
            foreach ($rentals as $rental) {
                $monthlyBalances = $this->calculateMonthlyBalancesForRentalOptimized($rental, $appliedYear);
                foreach ($selectedMonths as $monthIndex) {
                    $balancesByRental[$rental->id][$monthIndex] = (int) round(
                        max(0, (float) ($monthlyBalances[$monthIndex]['balance'] ?? 0)) * 100
                    );
                }
            }

            $vendorMonthlyBalances = $this->calculateVendorMonthlyBalances([], $appliedYear, $vendor->id);
            $balancesByMonth = [];
            $totalBalanceCents = 0;
            foreach ($selectedMonths as $monthIndex) {
                $balanceCents = (int) round(
                    max(0, (float) ($vendorMonthlyBalances[$monthIndex]['balance'] ?? 0)) * 100
                );
                $balancesByMonth[$monthIndex] = $balanceCents;
                $totalBalanceCents += $balanceCents;
            }

            if ($totalBalanceCents <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'selected_months' => 'There is no outstanding balance for the selected rent month(s).',
                ]);
            }

            $amountCents = $customAmount === null
                ? $totalBalanceCents
                : (int) round((float) $customAmount * 100);
            if ($amountCents <= 0 || $amountCents > $totalBalanceCents) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'custom_amount' => 'The payment must be greater than zero and cannot exceed the selected months’ balance.',
                ]);
            }

            $remainingCents = $amountCents;
            $allocationsByRental = [];
            foreach ($selectedMonths as $monthIndex) {
                if ($remainingCents <= 0) {
                    break;
                }

                $amountForMonthCents = min($remainingCents, $balancesByMonth[$monthIndex] ?? 0);
                $remainingForMonthCents = $amountForMonthCents;
                foreach ($rentals as $rental) {
                    if ($remainingForMonthCents <= 0) {
                        break;
                    }

                    $balanceCents = $balancesByRental[$rental->id][$monthIndex] ?? 0;
                    $allocatedCents = min($remainingForMonthCents, $balanceCents);
                    if ($allocatedCents > 0) {
                        $allocationsByRental[$rental->id][$monthIndex] = $allocatedCents;
                        $remainingForMonthCents -= $allocatedCents;
                    }
                }

                if ($remainingForMonthCents > 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'rental_ids' => 'The selected stalls cannot cover the Vendor Analysis balance for the selected month(s).',
                    ]);
                }

                $remainingCents -= $amountForMonthCents;
            }

            if ($remainingCents > 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'custom_amount' => 'The payment could not be allocated to the selected rent month(s).',
                ]);
            }

            $results = [];
            foreach ($rentals as $rental) {
                $monthAllocations = $allocationsByRental[$rental->id] ?? [];
                if ($monthAllocations === []) {
                    continue;
                }

                $rentalAmountCents = array_sum($monthAllocations);
                $result = $this->processPaymentForRental(
                    $rental,
                    $rentalAmountCents / 100,
                    'fully paid',
                    $paymentDate,
                    null,
                    $orNumber
                );
                if (! $result['success']) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'rental_ids' => $result['message'],
                    ]);
                }

                foreach ($monthAllocations as $monthIndex => $allocatedCents) {
                    $result['payment']->allocations()->create([
                        'applied_year' => $appliedYear,
                        'applied_month' => $monthIndex + 1,
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ]);
                }

                $result['selected_months'] = $selectedMonths;
                $result['applied_year'] = $appliedYear;
                $result['total_balance_paid'] = number_format($rentalAmountCents / 100, 2, '.', '');
                $result['custom_amount_used'] = $customAmount !== null;
                $results[] = $result;
            }

            return [
                'results' => $results,
                'total_balance_cents' => $totalBalanceCents,
                'amount_cents' => $amountCents,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded and applied to the selected rent month(s).',
            'payment_date' => $paymentDate->toDateString(),
            'applied_year' => $appliedYear,
            'selected_months' => $selectedMonths,
            'results' => $paymentResult['results'],
            'outstanding_balance' => number_format($paymentResult['total_balance_cents'] / 100, 2, '.', ''),
            'total_amount' => number_format($paymentResult['amount_cents'] / 100, 2, '.', ''),
        ]);
    }

    /**
     * Consume deposit for payment processing
     */
    public function depositConsumptionReport(Request $request)
    {
        abort_unless(
            in_array($request->user()?->role, ['admin', 'staff', 'collector', 'incharge_collector', 'main_collector'], true),
            403,
            'Administrator or staff access is required.'
        );

        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $report = AdminActivity::query()
            ->where('module', 'vendor_deposit')
            ->where('action', 'consume_deposit')
            ->with('admin:id,username,email,role')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json($report);
    }

    public function consumeDeposit(Request $request, $vendorId)
    {
        $vendor = VendorDetails::findOrFail($vendorId);

        $request->validate([
            'rental_ids' => 'required|array|min:1',
            'rental_ids.*' => 'required|integer|distinct|exists:rented,id',
            'amounts' => 'required|array',
            'amounts.*' => 'required|numeric|min:0',
            'payment_types' => 'required|array',
            'payment_types.*' => 'required|in:partial,fully paid,advance,daily',
            'electricity_amounts' => 'nullable|array',
            'electricity_amounts.*' => 'nullable|numeric|min:0|max:99999999.99',
            'advance_days' => 'nullable|array',
            'advance_days.*' => 'nullable|integer|min:0',
            'or_number' => 'nullable|string|max:50',
            'payment_date' => 'nullable|date|before_or_equal:today',
            'payment_id' => 'nullable|required_without_all:deposit_month,source_months|integer|exists:payments,id',
            'source_rental_ids' => 'nullable|required_without_all:payment_id,source_months|array|min:1',
            'source_rental_ids.*' => 'required|integer|distinct|exists:rented,id',
            'deposit_month' => 'required_without_all:payment_id,source_months|integer|min:0|max:11',
            'deposit_year' => 'required_with:deposit_month|integer|min:2000|max:2100',
            'source_months' => 'required_without_all:payment_id,deposit_month|array|min:1',
            'source_months.*.deposit_month' => 'required|integer|min:0|max:11',
            'source_months.*.deposit_year' => 'required|integer|min:2000|max:2100',
            'source_months.*.source_rental_ids' => 'nullable|array',
            'source_months.*.source_rental_ids.*' => 'required|integer|exists:rented,id',
            'consume_deposit' => 'required|boolean',
            'custom_amount' => 'nullable|numeric|min:0',
        ]);

        return DB::transaction(function () use ($request, $vendor) {
            $vendor = VendorDetails::whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $rentalIds = $request->input('rental_ids');
            $amounts = $request->input('amounts');
            $electricityAmounts = array_values($request->input('electricity_amounts') ?? []);
            $paymentTypes = $request->input('payment_types');
            $orNumber = $request->input('or_number') ?: null;
            $paymentDate = $request->filled('payment_date')
                ? Carbon::parse($request->input('payment_date'))
                : now();
            $customAmount = $request->input('custom_amount');
            $now = now();
            $results = [];

            if (count($rentalIds) !== count($amounts)
                || count($rentalIds) !== count($paymentTypes)
                || ($electricityAmounts !== [] && count($rentalIds) !== count($electricityAmounts))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Each selected stall must have exactly one payment amount and payment type.',
                ], 422);
            }

            $depositPayment = null;
            if ($request->filled('payment_id')) {
                $depositPayment = Payments::findOrFail($request->input('payment_id'));

                if ($depositPayment->vendor_id !== $vendor->id) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Deposit payment does not belong to this vendor.',
                    ], 403);
                }
            }

            if ($request->filled('source_months')) {
                $sourceMonthSelections = array_map(function ($sourceMonth) {
                    return [
                        'deposit_month' => (int) $sourceMonth['deposit_month'],
                        'deposit_year' => (int) $sourceMonth['deposit_year'],
                        'source_rental_ids' => array_values(array_unique(array_map(
                            'intval',
                            $sourceMonth['source_rental_ids'] ?? []
                        ))),
                    ];
                }, $request->input('source_months'));
            } else {
                $sourceRentalIds = array_values(array_unique(array_map(
                    'intval',
                    $request->input('source_rental_ids', [])
                )));
                if ($sourceRentalIds === [] && $depositPayment?->rented_id) {
                    $sourceRentalIds = [(int) $depositPayment->rented_id];
                }

                $sourceMonthSelections = [[
                    'deposit_month' => $request->filled('deposit_month')
                        ? (int) $request->input('deposit_month')
                        : Carbon::parse($depositPayment->payment_date)->month - 1,
                    'deposit_year' => $request->filled('deposit_month')
                        ? (int) $request->input('deposit_year')
                        : Carbon::parse($depositPayment->payment_date)->year,
                    'source_rental_ids' => $sourceRentalIds,
                ]];
            }

            $sourcePeriodKeys = array_map(
                fn ($sourceMonth) => $sourceMonth['deposit_year'].'-'.$sourceMonth['deposit_month'],
                $sourceMonthSelections
            );
            if (count(array_unique($sourcePeriodKeys)) !== count($sourcePeriodKeys)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'source_months' => 'Each deposit month can only be selected once.',
                ]);
            }
            usort($sourceMonthSelections, function ($left, $right) {
                return [$left['deposit_year'], $left['deposit_month']]
                    <=> [$right['deposit_year'], $right['deposit_month']];
            });

            // Get all rentals for this vendor
            $sourceYears = array_column($sourceMonthSelections, 'deposit_year');
            $balanceYears = array_unique(array_merge($sourceYears, [$paymentDate->year]));
            $yearStart = Carbon::create(min($balanceYears), 1, 1)->startOfDay();
            $yearEnd = Carbon::create(max($balanceYears), 12, 31)->endOfDay();
            $vendorRentals = $vendor->rented()
                ->with([
                    'stall.section',
                    'payments' => function ($paymentQuery) use ($yearStart, $yearEnd) {
                        $paymentQuery->select('id', 'rented_id', 'payment_date', 'status', 'amount', 'payment_type')
                            ->where(function ($query) use ($yearStart, $yearEnd) {
                                $query->whereBetween('payment_date', [$yearStart, $yearEnd])
                                    ->orWhereHas('allocations', function ($allocationQuery) use ($yearStart, $yearEnd) {
                                        $allocationQuery->whereBetween('applied_year', [
                                            $yearStart->year,
                                            $yearEnd->year,
                                        ]);
                                    });
                            })
                            ->with('allocations');
                    },
                ])
                ->get();
            $vendorRentalsById = $vendorRentals->keyBy('id');
            $vendorMonthlyBalancesByYear = [];
            foreach ($balanceYears as $sourceYear) {
                $vendorMonthlyBalancesByYear[$sourceYear] = $this->calculateVendorMonthlyBalances(
                    [],
                    $sourceYear,
                    $vendor->id
                );
            }

            $depositBalancesByPeriod = [];
            $availableDepositCents = 0;
            foreach ($sourceMonthSelections as $sourceMonth) {
                $monthIndex = $sourceMonth['deposit_month'];
                $monthYear = $sourceMonth['deposit_year'];
                if ($sourceMonth['source_rental_ids'] !== []) {
                    $selectedSourceBalances = collect();
                    foreach ($sourceMonth['source_rental_ids'] as $sourceRentalId) {
                        $sourceRental = $vendorRentalsById->get($sourceRentalId);
                        if (! $sourceRental || $sourceRental->vendor_id !== $vendor->id) {
                            return response()->json([
                                'success' => false,
                                'message' => 'A selected deposit source does not belong to this vendor.',
                            ], 422);
                        }

                        $balances = $this->calculateMonthlyBalancesForRentalOptimized($sourceRental, $monthYear);
                        $depositCents = (int) round((float) ($balances[$monthIndex]['deposit'] ?? 0) * 100);
                        if ($depositCents <= 0) {
                            return response()->json([
                                'success' => false,
                                'message' => 'Every selected source stall must have an available deposit for its month.',
                            ], 422);
                        }
                        $selectedSourceBalances->put($sourceRentalId, $depositCents);
                    }
                    $monthAvailableCents = $selectedSourceBalances->sum();
                } else {
                    $monthAvailableCents = (int) round(
                        (float) ($vendorMonthlyBalancesByYear[$monthYear][$monthIndex]['deposit'] ?? 0) * 100
                    );
                    if ($monthAvailableCents <= 0) {
                        return response()->json([
                            'success' => false,
                            'message' => 'The selected month has no available vendor deposit.',
                        ], 422);
                    }
                }

                $periodKey = $monthYear.'-'.$monthIndex;
                $depositBalancesByPeriod[$periodKey] = [
                    'selection' => $sourceMonth,
                    'available_cents' => $monthAvailableCents,
                ];
                $availableDepositCents += $monthAvailableCents;
            }

            $requestedAmountCents = array_sum(array_map(
                fn ($amount) => (int) round((float) $amount * 100),
                $amounts
            ));
            if ($requestedAmountCents <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'The deposit amount must be greater than zero.',
                ], 422);
            }
            $customAmountCents = $customAmount === null
                ? $requestedAmountCents
                : (int) round((float) $customAmount * 100);

            if ($customAmountCents !== $requestedAmountCents) {
                return response()->json([
                    'success' => false,
                    'message' => 'The payment allocations must add up to the deposit amount being consumed.',
                ], 422);
            }

            if ($requestedAmountCents > $availableDepositCents) {
                return response()->json([
                    'success' => false,
                    'message' => 'Insufficient deposit in the selected stalls. Available: ₱'.number_format($availableDepositCents / 100, 2).', Needed: ₱'.number_format($requestedAmountCents / 100, 2),
                ], 400);
            }

            foreach ($rentalIds as $rentalId) {
                $rental = $vendorRentalsById->get($rentalId);

                if (! $rental || $rental->vendor_id !== $vendor->id) {
                    return response()->json([
                        'success' => false,
                        'message' => 'A selected stall does not belong to this vendor.',
                    ], 403);
                }

                if ($rental->status === 'unoccupied') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Removed stalls can only be paid through Pay Balance.',
                    ], 422);
                }

                if ($rental->status === 'advance' && $rental->next_due_date) {
                    $nextDueDate = Carbon::parse($rental->next_due_date);

                    if ($nextDueDate->gt($now)) {
                        return response()->json([
                            'success' => false,
                            'message' => "This stall has an active advance payment and cannot be paid until {$nextDueDate->toDateString()}. Next due date: {$nextDueDate->toDateString()}.",
                        ], 422);
                    }
                }
            }

            $applicationYear = $paymentDate->year;
            $lastApplicableMonthIndex = $paymentDate->month - 2;
            $balancesByRental = [];
            $eligibleBalanceCents = 0;
            foreach ($rentalIds as $rentalId) {
                $monthlyBalances = $this->calculateMonthlyBalancesForRentalOptimized(
                    $vendorRentalsById->get($rentalId),
                    $applicationYear
                );
                for ($monthIndex = 0; $monthIndex <= $lastApplicableMonthIndex; $monthIndex++) {
                    $balanceCents = (int) round(
                        max(0, (float) ($monthlyBalances[$monthIndex]['balance'] ?? 0)) * 100
                    );
                    $balancesByRental[$rentalId][$monthIndex] = $balanceCents;
                    $eligibleBalanceCents += $balanceCents;
                }
            }

            if ($eligibleBalanceCents <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'The selected stalls have no outstanding balance before the payment month.',
                ], 422);
            }

            $totalAmountCents = min($requestedAmountCents, $eligibleBalanceCents);
            $totalAmountNeeded = $totalAmountCents / 100;
            $allocationsByRental = [];
            $remainingToApplyCents = $totalAmountCents;
            for ($monthIndex = 0; $monthIndex <= $lastApplicableMonthIndex; $monthIndex++) {
                foreach ($rentalIds as $rentalId) {
                    if ($remainingToApplyCents <= 0) {
                        break 2;
                    }

                    $balanceCents = $balancesByRental[$rentalId][$monthIndex] ?? 0;
                    $allocatedCents = min($remainingToApplyCents, $balanceCents);
                    if ($allocatedCents > 0) {
                        $allocationsByRental[$rentalId][$monthIndex] = $allocatedCents;
                        $remainingToApplyCents -= $allocatedCents;
                    }
                }
            }

            if ($remainingToApplyCents > 0) {
                throw new \RuntimeException('Unable to allocate the deposit to the selected stalls’ outstanding balances.');
            }

            $createdPaymentIds = [];
            $appliedTo = [];
            $appliedMonthReport = [];
            foreach ($allocationsByRental as $rentalId => $monthAllocations) {
                $rental = $vendorRentalsById->get($rentalId);
                $rentalAmountCents = array_sum($monthAllocations);
                $payment = Payments::create([
                    'rented_id' => $rental->id,
                    'vendor_id' => $rental->vendor_id,
                    'payment_type' => 'partial',
                    'amount' => number_format($rentalAmountCents / 100, 2, '.', ''),
                    'electricity_amount' => 0,
                    'or_number' => $orNumber,
                    'payment_date' => $paymentDate,
                    'missed_days' => 0,
                    'advance_days' => 0,
                    'status' => 'collected',
                ]);
                $createdPaymentIds[] = $payment->id;

                $allocatedMonths = [];
                foreach ($monthAllocations as $monthIndex => $allocatedCents) {
                    $payment->allocations()->create([
                        'applied_year' => $applicationYear,
                        'applied_month' => $monthIndex + 1,
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ]);
                    $allocatedMonths[] = [
                        'month' => Carbon::create($applicationYear, $monthIndex + 1, 1)->format('F'),
                        'year' => $applicationYear,
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ];
                    $appliedMonthReport[] = [
                        'rental_id' => $rental->id,
                        'stall_number' => $rental->stall?->stall_number,
                        'section_name' => $rental->stall?->section?->name,
                        'month' => Carbon::create($applicationYear, $monthIndex + 1, 1)->format('F'),
                        'year' => $applicationYear,
                        'amount' => number_format($allocatedCents / 100, 2, '.', ''),
                    ];
                }

                $appliedTo[] = [
                    'rental_id' => $rental->id,
                    'stall_number' => $rental->stall?->stall_number,
                    'section_name' => $rental->stall?->section?->name,
                    'amount' => number_format($rentalAmountCents / 100, 2, '.', ''),
                    'months' => $allocatedMonths,
                ];
                $results[] = [
                    'rental_id' => $rentalId,
                    'success' => true,
                    'message' => 'Deposit applied to outstanding rent month(s).',
                    'payment' => $payment,
                    'or_number' => $orNumber,
                ];
            }

            $remainingToDeductCents = $totalAmountCents;
            $sourceDeductions = [];
            $consumptionItems = [];
            foreach ($depositBalancesByPeriod as $periodBalance) {
                if ($remainingToDeductCents <= 0) {
                    break;
                }

                $selection = $periodBalance['selection'];
                $monthRemainingCents = min(
                    $periodBalance['available_cents'],
                    $remainingToDeductCents
                );
                $amountForMonthCents = $monthRemainingCents;
                $monthDeductions = [];

                $deductionResult = $this->deductDepositFromPayments(
                    $vendor,
                    $selection['deposit_month'] + 1,
                    $selection['deposit_year'],
                    $monthRemainingCents,
                    $createdPaymentIds,
                    $selection['source_rental_ids']
                );
                if ($deductionResult['amount_cents'] !== $monthRemainingCents) {
                    throw new \RuntimeException('Unable to deduct the full deposit from the selected month.');
                }

                foreach ($deductionResult['deductions'] as $sourceDeduction) {
                    $deduction = [
                        'deposit_month' => $selection['deposit_month'],
                        'deposit_year' => $selection['deposit_year'],
                        'rental_id' => $sourceDeduction['rental_id'],
                        'amount' => $sourceDeduction['amount_cents'] / 100,
                    ];
                    $sourceDeductions[] = $deduction;
                    $monthDeductions[] = $deduction;
                }

                $consumptionItems[] = [
                    'deposit_month' => $selection['deposit_month'],
                    'deposit_year' => $selection['deposit_year'],
                    'amount' => $amountForMonthCents / 100,
                    'source_deductions' => $monthDeductions,
                ];
                $remainingToDeductCents -= $amountForMonthCents;
            }

            if ($remainingToDeductCents > 0) {
                throw new \RuntimeException('Unable to deduct the full deposit from the selected stalls.');
            }

            $affectedPeriods = [];
            foreach ($consumptionItems as $item) {
                $affectedPeriods[$item['deposit_year'].'-'.$item['deposit_month']] = [
                    'month' => $item['deposit_month'] + 1,
                    'year' => $item['deposit_year'],
                ];
            }
            foreach ($allocationsByRental as $monthAllocations) {
                foreach (array_keys($monthAllocations) as $monthIndex) {
                    $affectedPeriods[$applicationYear.'-'.$monthIndex] = [
                        'month' => $monthIndex + 1,
                        'year' => $applicationYear,
                    ];
                }
            }
            foreach ($affectedPeriods as $period) {
                $this->recalculateMonthlyBalances($vendor, $period['month'], $period['year']);
            }

            $remainingDeposit = ($availableDepositCents - $totalAmountCents) / 100;
            $sourceMonthReport = array_map(function ($item) use ($vendorRentalsById) {
                $sourceDetails = array_map(function ($deduction) use ($vendorRentalsById) {
                    $rental = $vendorRentalsById->get($deduction['rental_id']);

                    return [
                        'rental_id' => $deduction['rental_id'],
                        'stall_number' => $rental?->stall?->stall_number,
                        'section_name' => $rental?->stall?->section?->name,
                        'amount' => number_format($deduction['amount'], 2, '.', ''),
                    ];
                }, $item['source_deductions']);

                return [
                    'month' => Carbon::create($item['deposit_year'], $item['deposit_month'] + 1, 1)->format('F'),
                    'year' => $item['deposit_year'],
                    'amount' => number_format($item['amount'], 2, '.', ''),
                    'sources' => $sourceDetails,
                ];
            }, $consumptionItems);
            $activity = AdminActivity::log(
                $request->user()->id,
                'consume_deposit',
                'vendor_deposit',
                'Consumed deposit for '.$vendor->first_name.' '.$vendor->last_name,
                null,
                [
                    'vendor_id' => $vendor->id,
                    'vendor_name' => $vendor->first_name.' '.$vendor->last_name,
                    'total_amount' => number_format($totalAmountNeeded, 2, '.', ''),
                    'source_months' => $sourceMonthReport,
                    'applied_to' => $appliedTo,
                    'applied_months' => $appliedMonthReport,
                    'payment_date' => $paymentDate->toDateString(),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Deposit consumed successfully.',
                'consumption_record_id' => $activity->id,
                'results' => $results,
                'total_amount_consumed' => $totalAmountNeeded,
                'remaining_deposit' => $remainingDeposit,
                'source_deductions' => $sourceDeductions,
                'applied_months' => $appliedMonthReport,
            ]);
        });
    }

    /**
     * Deduct deposit amount from payments, starting with highest amounts first
     */
    private function deductDepositFromPayments($vendor, $paymentMonth, $paymentYear, $amountToDeductCents, $excludedPaymentIds = [], $sourceRentalIds = [])
    {
        $monthStart = Carbon::create($paymentYear, $paymentMonth, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();

        $paymentQuery = Payments::where('vendor_id', $vendor->id)
            ->whereIn('status', ['paid', 'collected'])
            ->where('payment_type', '!=', 'unapplied')
            ->whereHas('rented', function ($query) use ($vendor) {
                $query->where('vendor_id', $vendor->id);
            })
            ->whereNotIn('id', $excludedPaymentIds)
            ->where(function ($query) use ($paymentMonth, $paymentYear, $monthStart, $monthEnd) {
                $query->whereHas('allocations', function ($allocationQuery) use ($paymentMonth, $paymentYear) {
                    $allocationQuery->where('applied_year', $paymentYear)
                        ->where('applied_month', $paymentMonth);
                })->orWhere(function ($unallocatedQuery) use ($monthStart, $monthEnd) {
                    $unallocatedQuery->whereDoesntHave('allocations')
                        ->whereBetween('payment_date', [$monthStart, $monthEnd]);
                });
            });

        if ($sourceRentalIds !== []) {
            $paymentQuery->whereIn('rented_id', $sourceRentalIds);
        }

        $allPayments = $paymentQuery
            ->with(['allocations' => function ($allocationQuery) use ($paymentMonth, $paymentYear) {
                $allocationQuery->where('applied_year', $paymentYear)
                    ->where('applied_month', $paymentMonth);
            }])
            ->orderByDesc('amount')
            ->lockForUpdate()
            ->get();

        $remainingToDeductCents = $amountToDeductCents;
        $actualDeductedCents = 0;
        $deductions = [];

        foreach ($allPayments as $payment) {
            if ($remainingToDeductCents <= 0) {
                break;
            }

            $allocation = $payment->allocations->first();
            $availableCents = (int) round(
                (float) ($allocation ? $allocation->amount : $payment->amount) * 100
            );
            if ($availableCents <= 0) {
                continue;
            }
            $deductCents = min($availableCents, $remainingToDeductCents);
            $newAmountCents = $availableCents - $deductCents;

            if ($allocation) {
                $allocation->amount = $newAmountCents / 100;
                $allocation->save();
            } elseif ($newAmountCents === 0) {
                $payment->delete();
            } else {
                $payment->amount = $newAmountCents / 100;
                $payment->save();
            }

            $remainingToDeductCents -= $deductCents;
            $actualDeductedCents += $deductCents;
            $deductions[] = [
                'rental_id' => (int) $payment->rented_id,
                'amount_cents' => $deductCents,
            ];
        }

        return [
            'amount_cents' => $actualDeductedCents,
            'deductions' => $deductions,
        ];
    }

    /**
     * Recalculate monthly balances after deposit consumption
     */
    private function recalculateMonthlyBalances($vendor, $paymentMonth, $paymentYear)
    {

        // Get all rentals for this vendor
        $vendorRentals = $vendor->rented()->with(['stall', 'payments.allocations'])->get();

        foreach ($vendorRentals as $rental) {

            // Get monthly balances for this rental
            $monthlyBalances = $rental->monthly_balances ?: [];

            // Find the balance for the specific month
            $monthIndex = $paymentMonth - 1; // Convert to 0-based index

            if (isset($monthlyBalances[$monthIndex])) {
                $balance = &$monthlyBalances[$monthIndex];

                // Recalculate total payments for this month
                $monthPayments = $rental->payments->whereIn('status', ['paid', 'collected']);
                $totalMonthPayments = $monthPayments->sum(fn ($payment) => (
                    $this->getAmountAppliedToMonth($payment, $paymentYear, $paymentMonth)
                ));

                // Calculate monthly rate
                $isMonthlyStall = $rental->stall && $rental->stall->is_monthly;
                if ($isMonthlyStall) {
                    $monthlyRate = $rental->monthly_rent ?: ($rental->stall->monthly_rate ?? 0);
                } else {
                    // For daily stalls, get the actual days in that month
                    $isLeapYear = ($paymentYear % 4 == 0 && ($paymentYear % 100 != 0 || $paymentYear % 400 == 0));
                    $daysInMonth = [31, $isLeapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$paymentMonth - 1];
                    $monthlyRate = $rental->daily_rent * $daysInMonth;
                }

                // Recalculate deposit
                $newDeposit = max(0, $totalMonthPayments - $monthlyRate);

                // Update the balance
                $balance['deposit'] = $newDeposit;
                $balance['total_payments'] = $totalMonthPayments;

                // Save updated monthly balances
                $rental->monthly_balances = $monthlyBalances;
                $rental->save();
            }
        }

    }
}
