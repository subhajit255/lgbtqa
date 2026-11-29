<?php

namespace App\Http\Controllers\Admin;

use \App\Models\Location;
use App\Http\Controllers\BaseController;
use App\Models\Event;
use App\Traits\CommonFunction;
use App\Traits\UploadAble;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EventController extends BaseController
{
    use CommonFunction;
    use UploadAble;

    public function index(Request $request)
    {
        $keyword = trim((string) $request->get('keyword', ''));
        $query = Event::query();

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('title', 'like', "%{$keyword}%")
                  ->orWhere('location_string', 'like', "%{$keyword}%")
                  ->orWhere('location', 'like', "%{$keyword}%")
                  ->orWhere('host_name', 'like', "%{$keyword}%")
                  ->orWhere('tags', 'like', "%{$keyword}%")
                  ->orWhere('source_attribution', 'like', "%{$keyword}%");
            });
        }

        $details = $query->latest()->paginate(15);
        return view('admin.event.index', compact('details'));
    }

    public function add(Request $request)
    {
        if ($request->post()) {
            $id = $request->id ?? NULL;

            $rules = [
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'about' => 'nullable|string',
                'event_date' => 'required|date',
                'start_time' => 'required_unless:is_all_day,1|nullable|string',
                'end_time' => 'nullable|string',
                'is_all_day' => 'boolean',
                'time_zone' => 'nullable|string|max:100',
                'location_id' => 'nullable|exists:locations,id',
                'location_string' => 'nullable|string|max:255',
                'host_name' => 'nullable|string|max:255',
                'host_type' => 'nullable|string|max:100',
                'host_pronouns' => 'nullable|string|max:100',
                'tags' => 'nullable|string|max:255',
                'audience' => 'nullable|string|max:255',
                'age_restriction' => 'required|in:16-17,18+,ALL',
                'official_ticket_url' => 'nullable|url|max:255',
                'source_attribution' => 'nullable|string|max:255',
                'admin_status' => 'required|in:DRAFT,SUBMITTED,IN_REVIEW,CHANGES_REQUESTED,APPROVED,PUBLISHED,PAUSED,EXPIRED,REVOKED,ARCHIVED',
            ];

            if (empty($id)) {
                $rules['file'] = 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:102400';
                $message = "Event Created Successfully";
            } else {
                $rules['file'] = 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:102400';
                $message = "Event Updated Successfully";
            }
            $rules['host_file'] = 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:102400';

            $request->validate($rules);

            DB::beginTransaction();
            try {
                $postData = [
                    "title" => $request->title,
                    "description" => $request->description,
                    "about" => $request->about,
                    "event_date" => $request->event_date,
                    "start_time" => $request->start_time ?? ($request->is_all_day ? '12:00 AM' : null),
                    "end_time" => $request->end_time,
                    "is_all_day" => $request->is_all_day ?? 0,
                    "time_zone" => $request->time_zone,
                    "location_id" => $request->location_id,
                    "location_string" => $request->location_string,
                    "host_name" => $request->host_name,
                    "host_type" => $request->host_type ?? 'PARTNER',
                    "host_pronouns" => $request->host_pronouns,
                    "tags" => $request->tags,
                    "audience" => $request->audience,
                    "age_restriction" => $request->age_restriction ?? 'ALL',
                    "official_ticket_url" => $request->official_ticket_url,
                    "source_attribution" => $request->source_attribution,
                    "admin_status" => $request->admin_status ?? 'DRAFT',
                    "is_active" => $request->is_active ?? 1,
                ];

                if (!empty($request->location_id)) {
                    $linkedLocation = Location::find($request->location_id);
                    if ($linkedLocation) {
                        $postData['lat'] = $linkedLocation->lat;
                        $postData['lng'] = $linkedLocation->lng;
                        if (empty($postData['location_string'])) {
                            $postData['location_string'] = $linkedLocation->address ?: $linkedLocation->name;
                        }
                    }
                }
                $postData['location'] = $postData['location_string'] ?? null;

                // Handle Event Main Image Upload
                if ($request->hasFile('file')) {
                    $image = $request->file('file');
                    $fileName = uniqid() . '.' . $image->getClientOriginalExtension();
                    $isFileUploaded = $this->uploadOne($image, config('constants.SITE_EVENT_IMAGE_UPLOAD_PATH'), $fileName, 'public');
                    if ($isFileUploaded) {
                        $postData['image'] = $fileName;
                    }
                }

                // Handle Host Profile Image Upload
                if ($request->hasFile('host_file')) {
                    $hostImage = $request->file('host_file');
                    $hostFileName = uniqid() . '_host.' . $hostImage->getClientOriginalExtension();
                    $isFileUploaded = $this->uploadOne($hostImage, config('constants.SITE_EVENT_IMAGE_UPLOAD_PATH'), $hostFileName, 'public');
                    if ($isFileUploaded) {
                        $postData['host_image'] = $hostFileName;
                    }
                }

                $details = Event::updateOrCreate(['id' => $id], $postData);
                DB::Commit();
            } catch (\Throwable $th) {
                DB::rollback();
                $status = false;
                $code = 500;
                $response = errorLogAndReturn($th);
                $message = config('constants.CATCH_ERROR_MSG');
                return $this->responseJson($status, $code, $message, $response);
            }

            $data = ['status' => true, 'message' => $message, 'data' => $details ?? null, 'url' => route('admin.event.list')];
            return response($data);
        }

        $details = null;
        if (!empty($request->uuid)) {
            $uuid = uuidtoid($request->uuid, 'events');
            $details = Event::query()->find($uuid);
        }

        $locations = Location::query()->where('is_active', 1)->whereIn('status', ['APPROVED', 'PUBLISHED'])->orderBy('name')->get();

        return view('admin.event.add', compact('details', 'locations'));
    }

    public function updateStatus(Request $request, $id)
    {
        $event = Event::findOrFail($id);

        $request->validate([
            'admin_status' => 'required|in:DRAFT,SUBMITTED,IN_REVIEW,CHANGES_REQUESTED,APPROVED,PUBLISHED,PAUSED,EXPIRED,REVOKED,ARCHIVED',
        ]);

        $event->admin_status = $request->admin_status;
        $event->save();

        return response(['status' => true, 'message' => 'Event status updated successfully']);
    }

    public function syncEventfrog(Request $request, \App\Services\EventfrogService $eventfrog)
    {
        @set_time_limit(120);

        try {
            $hasExistingEventfrog = Event::where('external_source', 'eventfrog')->exists();
            $isFull = $request->has('full') ? $request->boolean('full') : !$hasExistingEventfrog;

            $stats = $eventfrog->syncEvents([
                'full' => $isFull,
                'country' => $request->input('country', config('services.eventfrog.country', 'CH')),
                'days' => (int) $request->input('days', 3),
                'per_page' => (int) $request->input('per_page', 100),
                'max_pages' => (int) $request->input('max_pages', 1),
            ]);

            return response()->json([
                'status' => true,
                'message' => sprintf(
                    'Eventfrog sync complete: %d created, %d updated, %d skipped.',
                    $stats['created'],
                    $stats['updated'],
                    $stats['skipped']
                ),
                'data' => $stats,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Eventfrog sync failed: ' . $e->getMessage(),
            ], 500);
        }
    }
}
