<?php

namespace App\Http\Controllers;

use App\Models\Publication;
use App\Services\PublicationFileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PublicationController extends Controller
{
    public function __construct(private readonly PublicationFileService $files) {}

    /**
     * Display a listing of the resource.
     */
    public function index(): View
    {
        $publications = Publication::orderByDesc('year')
            ->orderByDesc('id')->get();

        return view('admin.publications.index', compact('publications'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): View
    {
        return view('admin.publications.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->savePublication($request);

        return redirect()->route('admin.publications.index')
            ->with('success', __('Publication was added successfully.'));
    }

    public function edit(Publication $publication): View
    {
        return view('admin.publications.edit', compact('publication'));
    }

    public function update(Request $request, Publication $publication): RedirectResponse
    {
        $this->savePublication($request, $publication);

        return redirect()->route('admin.publications.index')
            ->with('success', __('Publication was updated successfully.'));
    }

    public function file(Publication $publication, string $field): StreamedResponse
    {
        $path = $publication->getAttribute($field);
        abort_unless(is_string($path), 404);

        $disk = $this->files->diskFor($field, $path);
        abort_if($disk === null, 404);

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $disk->response($path, "publication-{$publication->id}.{$extension}", [
            'Content-Type' => match ($extension) {
                'pdf' => 'application/pdf',
                'doc' => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            },
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Publication $publication): RedirectResponse
    {
        $paths = array_filter($publication->only(array_keys(PublicationFileService::DIRECTORIES)));

        if ($publication->delete() === false) {
            throw new RuntimeException('Publication could not be deleted.');
        }

        $this->files->deleteUnreferenced($paths);

        return redirect()->route('admin.publications.index')
            ->with('success', __('Publication was deleted successfully.'));
    }

    /** @return array<string, mixed> */
    private function validatePublication(Request $request): array
    {
        $rules = [
            'allow_ai_analysis' => 'sometimes|boolean',
            'translations' => 'sometimes|array:uz',
            'translations.uz' => 'sometimes|array:title,abstract',
            'translations.uz.title' => 'nullable|string',
            'translations.uz.abstract' => 'nullable|string',
            'category' => 'required|in:international_journal,national_journal,international_conference,national_conference,monograph,book_chapter,book,other,software_license,handbook',
            'title' => 'required|string',
            'abstract' => 'nullable|string',
            'authors' => 'nullable|string',
            'source' => 'nullable|string|max:500',
            'year' => 'nullable|integer|between:1901,2155',
            'academic_year' => 'nullable|string|max:20',
            'pages' => 'nullable|string|max:50',
            'doi' => 'nullable|string|max:255',
            'language' => 'nullable|string|max:50',
            'indexed_database' => 'nullable|string|max:100',
            'citation' => 'nullable|string',
            'citation_format' => 'nullable|string|max:50',
        ];

        foreach (PublicationFileService::FORMATS as $field => $extensions) {
            $formats = implode(',', $extensions);
            $rules[$field] = ['nullable', 'file', "mimes:{$formats}", "extensions:{$formats}", 'max:10240'];
            $rules['remove_'.$field] = ['sometimes', 'accepted', 'prohibits:'.$field];
        }

        $validated = $request->validate($rules);
        $validated['allow_ai_analysis'] = $request->boolean('allow_ai_analysis');

        return $validated;
    }

    private function savePublication(
        Request $request,
        ?Publication $publication = null
    ): void {
        $validated = $this->validatePublication($request);
        $newFiles = [];

        try {
            foreach (PublicationFileService::DIRECTORIES as $field => $directory) {
                $remove = isset($validated['remove_'.$field]);
                unset($validated[$field], $validated['remove_'.$field]);

                if (! $remove && ! $request->hasFile($field)) {
                    continue;
                }

                if ($remove) {
                    $validated[$field] = null;

                    continue;
                }

                $upload = $request->file($field);
                $path = $upload->hashName($directory);

                if (! $this->files->validPath($field, $path)
                    || Storage::disk('local')->exists($path) || Storage::disk('public')->exists($path)
                    || $upload->store($directory, ['disk' => 'local', 'visibility' => 'private']) === false) {
                    throw ValidationException::withMessages([
                        $field => 'The file could not be saved.',
                    ]);
                }

                $newFiles[$field] = $validated[$field] = $path;
            }

            $oldFiles = DB::transaction(function () use ($publication, $validated): array {
                $record = $publication === null
                    ? new Publication
                    : Publication::query()->lockForUpdate()->findOrFail($publication->id);
                $changedFields = array_keys(array_intersect_key($validated, PublicationFileService::DIRECTORIES));
                $previous = array_filter($record->only($changedFields));

                if (! $record->fill($validated)->save()) {
                    throw new RuntimeException('Publication could not be saved.');
                }

                return $previous;
            });
        } catch (Throwable $exception) {
            $this->files->deleteUnreferenced($newFiles);
            throw $exception;
        }

        $this->files->deleteUnreferenced($oldFiles);
    }
}
