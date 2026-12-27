<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentPhotoTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_card_photo_uses_the_students_available_profile_photo(): void
    {
        $owner = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $student = $this->student([
            'user_id' => $owner->id,
            'card_photo' => 'student-submissions/cards/missing.png',
            'profile_photo' => 'student-submissions/profiles/available.png',
        ]);
        $image = file_get_contents(public_path('rasmlar/shogirdlar/odam.png'));
        Storage::disk('local')->put($student->profile_photo, $image);

        $response = $this->get(route('student.photo', [$student, 'card_photo']));

        $response->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($image, $response->streamedContent());
    }

    public function test_missing_public_photos_use_the_placeholder(): void
    {
        $student = $this->student(['card_photo' => 'students/cards/missing.png']);

        $response = $this->get(route('student.photo', [$student, 'card_photo']));

        $response->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame(
            realpath(public_path('rasmlar/shogirdlar/odam.png')),
            $response->baseResponse->getFile()->getRealPath(),
        );
    }

    public function test_pending_students_photos_are_inaccessible_to_guests(): void
    {
        $student = $this->student(['status' => 'pending', 'profile_photo' => 'student-submissions/profiles/private.png']);
        Storage::disk('local')->put($student->profile_photo, file_get_contents(public_path('rasmlar/shogirdlar/odam.png')));

        $this->get(route('student.photo', [$student, 'card_photo']))->assertNotFound();
    }

    /** @param array{user_id?: int, status?: string, card_photo?: string, profile_photo?: string} $attributes */
    private function student(array $attributes): Student
    {
        $student = new Student;
        $student->forceFill($attributes + ['status' => 'approved', 'category' => 'bachelor', 'name' => 'Test student'])->save();

        return $student;
    }
}
