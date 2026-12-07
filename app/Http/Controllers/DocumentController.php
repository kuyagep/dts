<?php

namespace App\Http\Controllers;

use App\Models\BatchTransmittal;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\DocumentRoute;
use App\Models\DocumentType;
use App\Models\Office;
use App\Models\User;
use App\Notifications\DocumentStatusChangedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class DocumentController extends Controller
{
    /**
     * Display listing of all tracked documents.
     */
    public function index(Request $request)
    {
        $query = Document::with(['documentType', 'originatingOffice', 'currentOffice', 'currentCustodian']);

        // Search filter
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('tracking_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // Status filter
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $documents = $query->latest()->paginate(10);

        return view('documents.index', compact('documents'));
    }

    /**
     * Display queue of incoming documents for the user's office.
     */
    public function incoming(Request $request)
    {
        $user = auth()->user();
        $search = $request->input('search');
        $officeId = $request->input('office_id');
        $offices = Office::where('is_active', true)->orderBy('name')->get();
        $documents = Document::with(['documentType', 'originatingOffice', 'creator'])
            ->where('destination_office_id', $user->office_id) //added this to filter only documents for the user's office
            ->where('status', 'In Transit')
            // ->whereHas('routes', function ($q) use ($userOfficeId) {
            //     $q->where('to_office_id', $userOfficeId)->where('status', 'In Transit');
            // })
            // Search by tracking number, title, or description
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('tracking_number', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            // Filter by sender / originating office
            ->when($officeId, function ($query, $officeId) {
                $query->where(function ($q) use ($officeId) {
                    $q->where('originating_office_id', $officeId)
                        ->orWhereHas('routes', function ($routeQuery) use ($officeId) {
                            $routeQuery->where('from_office_id', $officeId)
                                ->where('status', 'In Transit');
                        });
                });
            })
            ->latest('updated_at')
            ->paginate(100)->withQueryString();

        return view('documents.incoming', compact('documents', 'offices', 'search', 'officeId'));
    }

    /**
     * Move document to Archived Vault.
     */
    public function archive(Request $request, Document $document)
    {
        $user = auth()->user();

        DB::transaction(function () use ($document, $user, $request) {
            $document->update([
                'status' => 'Archived',
                'current_custodian_id' => $user->id,
            ]);

            DocumentLog::create([
                'document_id' => $document->id,
                'user_id'     => $user->id,
                'office_id'   => $user->office_id,
                'action'      => 'ARCHIVED',
                'remarks'     => $request->input('remarks', 'Filed in official archive vault.'),
            ]);
        });

        return redirect()->route('documents.pending')->with('success', "Document {$document->tracking_number} moved to archive vault.");
    }
    /**
     * Display the Archived Vault.
     * Regular users see only documents they created/originated.
     * Admins/Super Admins see all archived documents.
     */
    public function archived()
    {
        $user = auth()->user();

        $query = Document::where('status', 'Archived')
            ->with(['documentType', 'originatingOffice', 'creator', 'currentOffice']);

        // Non-admin users can only view archived documents if they are the original owner/creator
        if (!$user->hasAnyRole(['Super Admin', 'Administrator'])) {
            $query->where('created_by', $user->id);
        }

        $documents = $query->latest()->paginate(10);

        return view('documents.archived', compact('documents'));
    }

    /**
     * Show form for creating a document.
     */
    public function create()
    {
        $documentTypes = DocumentType::where('is_active', true)->orderBy('name')->get();
        $offices = Office::where('is_active', true)->orderBy('name')->get();

        return view('documents.create', compact('documentTypes', 'offices'));
    }

    /**
     * Store new document and dispatch route.
     */
    public function store(Request $request)
    {
        $user = auth()->user();
        $receiveImmediately = $request->input('action') === 'save_and_receive';


        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'document_type_id' => 'required|exists:document_types,id',
            'priority' => 'required|in:Normal,Urgent,Immediate',
            // Destination office is only required if NOT receiving immediately
            'destination_office_id' => $receiveImmediately ? 'nullable|exists:offices,id' : 'required|exists:offices,id',
            'description' => 'nullable|string',
            'remarks' => 'nullable|string|max:500',
        ]);



        DB::transaction(function () use ($validated, $user, $request, $receiveImmediately, &$document) {
            $targetOfficeId = $receiveImmediately
                ? $user->office_id
                : $validated['destination_office_id'];
            $status = $receiveImmediately ? 'Received' : 'In Transit';

            $prefix = now()->format('ym') . '-';
            $attempts = 0;

            do {
                $digits = $attempts > 15 ? 5 : 4;
                $max = (int) str_repeat('9', $digits);
                $trackingNumber = $prefix . str_pad(random_int(1, $max), $digits, '0', STR_PAD_LEFT);
                $attempts++;
            } while (Document::where('tracking_number', $trackingNumber)->exists());

            $document = Document::create([
                'tracking_number' => $trackingNumber,
                'title' => $validated['title'],
                'document_type_id' => $validated['document_type_id'],
                'description' => $validated['description'] ?? null,
                'priority' => $validated['priority'],
                'status' => $status,
                'originating_office_id' => $user->office_id,
                'current_office_id' => $user->office_id,
                'destination_office_id' =>  $targetOfficeId,
                'created_by' => $user->id,
                'current_custodian_id' => $user->id,
            ]);


            DocumentRoute::create([
                'document_id' => $document->id,
                'from_office_id' => $user->office_id,
                'to_office_id' => $targetOfficeId,
                'status' => 'In Transit',
                'remarks' => $validated['remarks'] ?? 'Document created and dispatched.',
            ]);

            DocumentLog::create([
                'document_id' => $document->id,
                'user_id' => $user->id,
                'action' => $receiveImmediately ? 'Created & Received' : 'Created & Routed',
                'from_status' => 'Draft',
                'to_status' => 'In Transit',
                'office_id'   => $user->office_id,
                'remarks' => $receiveImmediately
                    ? 'Document encoded and immediately received at originating office.'
                    : 'Document created and routed to destination office.',
                'ip_address' => $request->ip(),
            ]);

            // Notify all approved personnel in the receiving office
            $receivingOfficeUsers = User::where('office_id', $request->destination_office_id)
                ->where('status', 'approved')
                ->get();

            Notification::send(
                $receivingOfficeUsers,
                new DocumentStatusChangedNotification($document, 'incoming', $user)
            );


            // Only dispatch Incoming notification if routed to another office
            if (!$receiveImmediately && $document->current_office_id) {
                $receivingUsers = User::where('office_id', $document->current_office_id)
                    ->where('status', 'approved')
                    ->get();

                Notification::send(
                    $receivingUsers,
                    new DocumentStatusChangedNotification($document, 'incoming', $user)
                );
            }
        });

        return redirect()->route('documents.show', $document->id)
            ->with('success', $receiveImmediately
                ? 'Document created and marked as Received.'
                : 'Document created and routed to destination office.');
    }


    /**
     * Display pending documents for current office queue.
     */


    public function pending(Request $request)
    {
        $user = auth()->user();
        $search = $request->input('search');
        $typeId = $request->input('document_type_id');

        $documents = Document::with(['documentType', 'originatingOffice', 'currentCustodian'])
            ->whereIn('status', ['Received', 'In Review']) // Adjust if your status casing is 'Pending'
            // Scope to user's office unless SuperAdmin/Admin (keep your existing office scope here)
            ->when(!$user->hasAnyRole(['SuperAdmin', 'Admin']), function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('current_office_id', $user->office_id)
                        ->orWhere('originating_office_id', $user->office_id);
                });
            })
            // Search Filter
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('tracking_number', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhereHas('originatingOffice', function ($officeQuery) use ($search) {
                            $officeQuery->where('name', 'like', "%{$search}%")
                                ->orWhere('code', 'like', "%{$search}%");
                        });
                });
            })
            // Optional Document Type Filter
            ->when($typeId, function ($query, $typeId) {
                $query->where('document_type_id', $typeId);
            })
            ->latest()
            ->paginate(100)
            ->withQueryString(); // Keeps ?search= and ?document_type_id= when clicking pagination links

        $documentTypes = DocumentType::where('is_active', true)->orderBy('name')->get();
        $offices = Office::where('is_active', true)->orderBy('name')->get();
        return view('documents.pending', compact('documents', 'documentTypes', 'search', 'typeId', 'offices'));
    }

    /**
     * Mark document as Released to recipient.
     */
    public function release(Request $request, Document $document)
    {
        $validated = $request->validate([
            'released_to' => 'required|string|max:255',
            'remarks'     => 'nullable|string|max:500',
        ]);

        $user = auth()->user();

        DB::transaction(function () use ($document, $user, $validated) {
            $document->update([
                'status' => 'Released',
                'current_custodian_id' => $user->id,
            ]);

            DocumentLog::create([
                'document_id' => $document->id,
                'user_id'     => $user->id,
                'action'      => 'RELEASED',
                'remarks'     => "Released to: {$validated['released_to']}. Notes: " . ($validated['remarks'] ?? 'None'),
            ]);
        });

        return redirect()->route('documents.pending')->with('success', "Document {$document->tracking_number} released successfully.");
    }


    public function released(Request $request)
    {
        $user = auth()->user();
        $search = $request->input('search');
        $officeId = $request->input('office_id');

        $offices = Office::where('is_active', true)->orderBy('name')->get();

        // Fetch ONLY documents released by the current user's office
        $documents = Document::where(function ($query) use ($user) {
            // 1. Document is currently marked 'Released' while under the user's office
            $query->where(function ($q) use ($user) {
                $q->where('status', 'Released')
                    ->where('current_office_id', $user->office_id);
            })
                // 2. OR the user's office recorded a 'Released' route action on the document
                ->orWhereHas('routes', function ($routeQuery) use ($user) {
                    $routeQuery->where('from_office_id', $user->office_id)
                        ->where('status', 'Released');
                });
        })
            // Search by tracking number, title, or description
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('tracking_number', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            // Filter by destination / current office
            ->when($officeId, function ($query, $officeId) {
                $query->where('current_office_id', $officeId);
            })
            ->with([
                'documentType',
                'originatingOffice',
                'currentOffice',
                'creator',
                'routes' => function ($q) use ($user) {
                    $q->where('from_office_id', $user->office_id)
                        ->where('status', 'Released')
                        ->with('toOffice')
                        ->latest();
                },
            ])
            ->latest('updated_at')
            ->paginate(20)
            ->withQueryString();

        return view('documents.released', compact('documents', 'offices', 'search', 'officeId'));
    }

    public function printReleasedTransmittal(Request $request)
    {
        $request->validate([
            'document_ids' => ['required', 'array', 'min:1'],
            'document_ids.*' => ['required', 'exists:documents,id'],
        ], [
            'document_ids.required' => 'Please select at least one released document to print a transmittal.',
        ]);

        $user = auth()->user();

        // Fetch only the selected documents that were released by the current user's office
        $documents = Document::whereIn('id', $request->document_ids)
            ->where(function ($query) use ($user) {
                $query->where(function ($q) use ($user) {
                    $q->where('status', 'Released')
                        ->where('current_office_id', $user->office_id);
                })
                    ->orWhereHas('routes', function ($routeQuery) use ($user) {
                        $routeQuery->where('from_office_id', $user->office_id)
                            ->where('status', 'Released');
                    });
            })
            ->with([
                'documentType',
                'originatingOffice',
                'currentOffice',
                'routes' => function ($q) use ($user) {
                    $q->where('from_office_id', $user->office_id)
                        ->where('status', 'Released')
                        ->with('toOffice')
                        ->latest();
                },
            ])
            ->orderBy('tracking_number')
            ->get();

        if ($documents->isEmpty()) {
            return redirect()->route('documents.released')
                ->with('error', 'No valid released documents were found for your selection.');
        }

        return view('documents.print-transmittal', [
            'documents' => $documents,
            'senderOffice' => $user->office,
            'preparedBy' => $user,
            'transmittalNo' => 'TRN-' . now()->format('Ymd-His'),
        ]);
    }
    /**
     * Show document details, routing path, and audit log.
     */
    public function show(Document $document)
    {
        $document->load([
            'documentType',
            'originatingOffice',
            'currentOffice',
            'creator',
            'currentCustodian',
            'routes.fromOffice',
            'routes.toOffice',
            'routes.assignedUser',
            'logs.user'
        ]);

        $offices = Office::where('is_active', true)->where('id', '!=', auth()->user()->office_id)->get();

        return view('documents.show', compact('document', 'offices'));
    }


    /**
     * Mark document as Received by current office/custodian.
     */
    public function receive(Request $request, Document $document)
    {
        $user = auth()->user();

        DB::transaction(function () use ($document, $user, $request) {
            // Update document state
            $document->update([
                'status' => 'Received',
                'current_office_id' => $user->office_id,
                'current_custodian_id' => $user->id,
            ]);

            // DocumentRoute::create([
            //     'document_id' => $document->id,
            //     'from_office_id' => $user->office_id,
            //     'to_office_id' => $user->office_id,
            //     'status' => 'Received',
            //     'received_at' => now(),
            //     'remarks' => $validated['remarks'] ?? 'Document recieved and review.',
            // ]);

            // Record in audit log
            DocumentLog::create([
                'document_id' => $document->id,
                'user_id'     => $user->id,
                'office_id'   => $user->office_id,
                'action'      => 'RECEIVED',
                'remarks'     => $request->input('remarks', 'Document received into office queue.'),
            ]);
        });

        return redirect()->back()->with('success', "Document {$document->tracking_number} received successfully.");
    }

    /**
     * Dispatch / Forward document to another office.
     */
    public function forward(Request $request, Document $document)
    {
        $validated = $request->validate([
            'to_office_id' => 'required|exists:offices,id',
            'remarks'      => 'nullable|string|max:500',
        ]);

        $user = auth()->user();
        $fromOfficeId = $document->current_office_id;

        DB::transaction(function () use ($document, $user, $validated, $fromOfficeId) {
            // Update document state to In Transit
            $document->update([
                'status' => 'In Transit',
                'current_office_id' => $validated['to_office_id'],
                'current_custodian_id' => null, // Pending intake by target office clerk
                'destination_office_id' => $validated['to_office_id'],
            ]);
            $officeName = Office::find($validated['to_office_id'])->name ?? 'Unknown Office';
            // Create route transition history
            DocumentRoute::create([
                'document_id'    => $document->id,
                'from_office_id' => $fromOfficeId,
                'to_office_id'   => $validated['to_office_id'],
                'status'   => 'In Transit',
                'remarks'        => $validated['remarks'] ?? null,
                // 'step_number' => 1,
                // 'sender_id'      => $user->id,
            ]);

            // Audit log
            DocumentLog::create([
                'document_id' => $document->id,
                'user_id'     => $user->id,
                'office_id'   => $fromOfficeId,
                'action'      => 'FORWARDED',
                'remarks'     => $validated['remarks'] ?? "Forwarded to Office ID: " . $officeName,
                // 'ip_address' => $request->ip(),
            ]);

            // Notify all approved personnel in the receiving office
            $receivingOfficeUsers = User::where('office_id', $validated['to_office_id'])
                ->where('status', 'approved')
                ->get();

            Notification::send(
                $receivingOfficeUsers,
                new DocumentStatusChangedNotification($document, 'incoming', $user)
            );
        });

        return redirect()->route('documents.pending')->with('success', "Document {$document->tracking_number} dispatched successfully.");
    }

    /**
     * Finalize and Approve document.
     */
    public function approve(Request $request, Document $document)
    {
        $user = auth()->user();

        DB::transaction(function () use ($document, $user, $request) {
            // Mark document as Approved
            $document->update([
                'status' => 'Approved',
                'current_custodian_id' => $user->id,
            ]);

            // Audit log
            DocumentLog::create([
                'document_id' => $document->id,
                'user_id'     => $user->id,
                'office_id'   => $user->office_id,
                'action'      => 'APPROVED',
                'remarks'     => $request->input('remarks', 'Document officially approved.'),
            ]);
        });

        return redirect()->back()->with('success', "Document {$document->tracking_number} approved and finalized.");
    }

    /**
     * Display list of documents dispatched / forwarded from current office.
     */
    public function forwarded()
    {
        $user = auth()->user();

        // Fetch documents where the user's office is the originating office OR has routed the document out
        $documents = Document::where('originating_office_id', $user->office_id)
            ->where('current_office_id', '!=', $user->office_id)
            ->with(['documentType', 'currentOffice', 'creator'])
            ->latest()
            ->paginate(10);

        return view('documents.forwarded', compact('documents'));
    }

    /**
     * Mark document as Completed / Filed in the current office.
     */
    public function complete(Request $request, Document $document)
    {
        $user = auth()->user();

        DB::transaction(function () use ($document, $user, $request) {
            // Update status to Completed and assign current user as final custodian
            $document->update([
                'status' => 'Completed',
                'current_custodian_id' => $user->id,
            ]);

            DocumentRoute::create([
                'document_id'    => $document->id,
                'from_office_id' => $user->office_id,
                'to_office_id'   => $user->office_id,
                'status'   => 'Completed',
                'remarks'        => $request->input('remarks', 'Document action completed and filed in office.'),
            ]);

            // Create entry in Audit Log
            DocumentLog::create([
                'document_id' => $document->id,
                'user_id'     => $user->id,
                'office_id'   => $user->office_id,
                'action'      => 'COMPLETED',
                'remarks'     => $request->input('remarks', 'Document action completed and filed in office.'),
            ]);

            // Notify creator if the completer is not the creator
            if ($document->creator && $document->creator->id !== $user->id) {
                $document->creator->notify(
                    new DocumentStatusChangedNotification($document, 'completed', $user)
                );
            }
        });

        return redirect()->route('documents.pending')->with('success', "Document {$document->tracking_number} marked as Completed / Filed successfully.");
    }

    /**
     * Display list of completed / filed documents for current office.
     */
    public function completed()
    {
        $user = auth()->user();

        $documents = Document::where('current_office_id', $user->office_id)
            ->where('status', 'Completed')
            ->with(['documentType', 'originatingOffice', 'currentCustodian'])
            ->latest()
            ->paginate(10);

        return view('documents.completed', compact('documents'));
    }

    /**
     * Display list of documents currently in transit dispatched by the user's office.
     */
    public function transit(Request $request)
    {
        $user = auth()->user();
        $search = $request->input('search');
        $officeId = $request->input('office_id');

        $offices = Office::where('is_active', true)->orderBy('name')->get();

        // Fetch documents where the active route from the user's office is 'In Transit'
        $documents = Document::where('status', 'In Transit')
            ->whereHas('routes', function ($query) use ($user) {
                $query->where('from_office_id', $user->office_id)
                    ->where('status', 'In Transit');
            })
            // Search by tracking number, title, or description
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('tracking_number', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            // Filter by destination office / department
            ->when($officeId, function ($query, $officeId) {
                $query->where('current_office_id', $officeId);
            })
            ->with(['documentType', 'currentOffice', 'creator'])
            ->latest()
            ->paginate(200)
            ->withQueryString(); // Preserves search & office filters across pagination links

        return view('documents.transit', compact('documents', 'offices', 'search', 'officeId'));
    }

    /**
     * Generate printable batch transmittal slip for selected documents.
     */
    public function generateTransmittal(Request $request)
    {
        $validated = $request->validate([
            'document_ids'   => 'required|array|min:1',
            'document_ids.*' => 'exists:documents,id',
        ]);

        $documents = Document::whereIn('id', $validated['document_ids'])
            ->with(['documentType', 'currentOffice', 'originatingOffice', 'creator'])
            ->get();

        return view('documents.print_transmittal', compact('documents'));
    }

    /**
     * Display a list of documents authored/created by the logged-in user.
     */
    public function myDocuments(Request $request)
    {
        $user = auth()->user();

        $query = Document::where('created_by', $user->id)
            ->with(['documentType', 'currentOffice', 'originatingOffice']);

        // Optional status filter
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Optional search filter
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('tracking_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $documents = $query->latest()->paginate(10);

        return view('documents.my_documents', compact('documents'));
    }


    /**
     * Store a batch transmittal and return the printable view.
     */
    public function dispatchBatch(Request $request)
    {
        $validated = $request->validate([
            'document_ids'   => 'required|array|min:1',
            'document_ids.*' => 'exists:documents,id',
            'to_office_id'   => 'required|exists:offices,id',
            'remarks'        => 'nullable|string|max:500',
        ]);

        $user = auth()->user();

        // 1. Create Master Batch Transmittal
        $batch = BatchTransmittal::create([
            'batch_number'   => 'TR-' . date('Ymd') . '-' . strtoupper(Str::random(4)),
            'from_office_id' => $user->office_id,
            'to_office_id'   => $validated['to_office_id'],
            'dispatched_by'  => $user->id,
            'status'         => 'In Transit',
            'remarks'        => $validated['remarks'] ?? null,
        ]);

        // 2. Attach documents to batch and update routes
        foreach ($validated['document_ids'] as $docId) {
            $doc = Document::findOrFail($docId);

            $doc->update([
                'status'            => 'In Transit',
                'current_office_id' => $validated['to_office_id'],
            ]);

            DocumentRoute::create([
                'document_id'          => $doc->id,
                'batch_transmittal_id' => $batch->id,
                'from_office_id'       => $user->office_id,
                'to_office_id'         => $validated['to_office_id'],
                // 'action_taken'         => 'Dispatched via Batch Transmittal',
                'status'               => 'In Transit',
                'remarks'              => $validated['remarks'] ?? 'Dispatched via Batch Transmittal',
            ]);
        }

        $batch->load(['routes.document.documentType', 'fromOffice', 'toOffice', 'dispatcher']);

        // Return the printable transmittal slip view directly
        return view('batches.print', compact('batch'));
    }

    /**
     * Display a list of documents created by the authenticated user that have been rejected.
     */
    public function rejected(Request $request)
    {
        $user = auth()->user();

        $query = Document::where('created_by', $user->id)
            ->where('status', 'Rejected')
            ->with(['documentType', 'currentOffice', 'routes' => function ($q) {
                $q->where('status', 'Rejected')->latest();
            }]);

        // Optional Search Filter
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('tracking_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $documents = $query->latest()->paginate(10);

        return view('documents.rejected', compact('documents'));
    }


    /**
     * Show the form for editing the specified document.
     */
    public function edit(Document $document)
    {
        $user = auth()->user();

        // Prevent regular users from editing once received or completed
        if (!$user->hasAnyRole(['SuperAdmin', 'Admin'])) {
            if ($document->created_by !== $user->id || in_array($document->status, ['received', 'completed'])) {
                return redirect()->route('documents.show', $document->id)
                    ->with('error', 'You can no longer edit this document because it has already been received or completed.');
            }
        }

        $documentTypes = DocumentType::where('is_active', true)->orderBy('name')->get();
        $offices = Office::orderBy('name')->get(); // Pass offices to view
        return view('documents.edit', compact('document', 'documentTypes', 'offices'));
    }

    /**
     * Update the document and route/forward to the selected destination office.
     */
    public function update(Request $request, Document $document)
    {
        $validated = $request->validate([
            'title'                 => 'required|string|max:255',
            'document_type_id'      => 'required|exists:document_types,id',
            'description'           => 'nullable|string',
            'destination_office_id' => 'required|exists:offices,id|different:current_office_id',
        ], [
            'destination_office_id.different' => 'Destination office cannot be your current office.',
        ]);

        $user = auth()->user();
        $fromOfficeId = $document->current_office_id ?? $user->office_id;
        $toOfficeId = $validated['destination_office_id'];


        // Set document status to In Transit & transfer current custody
        $validated['current_office_id'] = $toOfficeId;
        $validated['status'] = 'In Transit';

        $document->update($validated);

        // Create route history entry for the forward action
        DocumentRoute::create([
            'document_id'    => $document->id,
            'from_office_id' => $fromOfficeId,
            'to_office_id'   => $toOfficeId,
            'status'         => 'In Transit',
            'remarks'        => 'Document details updated and forwarded to destination office.',
            'created_at'     => now(),
        ]);

        return redirect()->route('documents.my-documents')
            ->with('success', 'Document successfully updated and forwarded.');
    }


    public function logs(Request $request)
    {
        $user = auth()->user();
        $search = $request->input('search');
        $officeId = $request->input('office_id');
        $action = $request->input('action');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        $offices = Office::where('is_active', true)->orderBy('name')->get();

        // Base filtered query shared by statistics and paginated list
        $baseQuery = DocumentLog::query()
            ->when(!$user->hasAnyRole(['Admin', 'Super Admin']), function ($query) use ($user) {
                $query->where('office_id', $user->office_id);
            })
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('remarks', 'like', "%{$search}%")
                        ->orWhereHas('document', function ($docQuery) use ($search) {
                            $docQuery->where('tracking_number', 'like', "%{$search}%")
                                ->orWhere('title', 'like', "%{$search}%");
                        })
                        ->orWhereHas('user', function ($userQuery) use ($search) {
                            $userQuery->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->when($officeId, function ($query, $officeId) {
                $query->where('office_id', $officeId);
            })
            ->when($action, function ($query, $action) {
                $query->where('action', $action);
            })
            ->when($startDate, function ($query, $startDate) {
                $query->whereDate('created_at', '>=', $startDate);
            })
            ->when($endDate, function ($query, $endDate) {
                $query->whereDate('created_at', '<=', $endDate);
            });

        // Aggregate counts by action in a single SQL query
        $actionCounts = (clone $baseQuery)
            ->selectRaw('UPPER(action) as action_type, COUNT(*) as total')
            ->groupBy('action_type')
            ->pluck('total', 'action_type');

        $stats = [
            'total_logs' => $actionCounts->sum(),
            'today_logs' => (clone $baseQuery)->whereDate('created_at', today())->count(),
            'created'    => $actionCounts['CREATED'] ?? 0,
            'received'   => $actionCounts['RECEIVED'] ?? 0,
            'forwarded'  => ($actionCounts['FORWARDED'] ?? 0) + ($actionCounts['RELEASED'] ?? 0),
            'completed'  => ($actionCounts['COMPLETED'] ?? 0) + ($actionCounts['APPROVED'] ?? 0),
            'rejected'   => $actionCounts['REJECTED'] ?? 0,
        ];

        $logs = (clone $baseQuery)
            ->with(['document.documentType', 'user', 'office'])
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return view('documents.logs', compact(
            'logs',
            'offices',
            'stats',
            'search',
            'officeId',
            'action',
            'startDate',
            'endDate'
        ));
    }
}
