<?php

namespace App\Http\Controllers;
use Laravel\Socialite\Facades\Socialite;
// use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\User;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use App\Models\Redemption;
use App\Models\Reward;
use App\Models\Order;

class UserController extends Controller
{
     public function showLoginForm()
    {
        return view('user.auth.login'); // Create this Blade view
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'user_email' => ['required', 'email'],
            'password' => ['required'],
        ]);

    // Custom field mapping for Auth
        if (Auth::guard('user')->attempt(['user_email' => $credentials['user_email'], 'password' => $credentials['password']])) {
            $request->session()->regenerate();
            return redirect()->intended('/dashboard'); // Adjust your redirect target
        }

        return back()->withErrors([
            'user_email' => 'The provided credentials do not match our records.',
        ])->withInput();
    }



    public function showRegisterForm()
    {
        $companies = Company::all();
        return view('user.auth.register', compact('companies'));
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'user_name' => 'required|string|max:255',
            'user_email' => 'required|email|unique:users,user_email',
            'password' => 'required|string|min:6|confirmed', // Laravel will look for "password_confirmation"
            'company_id' => 'required|exists:companies,company_id',
        ]);

        try {
            User::create([
                'user_name' => $validated['user_name'],
                'user_email' => $validated['user_email'],
                'user_password' => Hash::make($validated['password']), // ✅ custom column
                'company_id' => $validated['company_id'],
            ]);

            return redirect()->route('login')->with('success', 'Registration successful. Please log in.');
        } catch (\Exception $e) {
            return back()->withInput()->withErrors([
            'registration_error' => 'Something went wrong. Please try again.',
            ]);
        }
    }

    // Update profile
    public function updateProfile(Request $request)
    {
        $validated = $request->validate([
            'user_name' => 'required|string|max:255',
            'user_email' => 'required|email|unique:users,user_email,' . Auth::guard('user')->user()->user_id . ',user_id',
            'password' => 'nullable|string|min:6|confirmed',
            'profile_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ]);

        try {
            $user = Auth::guard('user')->user();
            $user->user_name = $validated['user_name'];
            $user->user_email = $validated['user_email'];

            if ($request->hasFile('profile_image')) {
                if ($user->profile_image && file_exists(public_path($user->profile_image))) {
                unlink(public_path($user->profile_image));
                }

                $imageName = time() . '_' . $request->file('profile_image')->getClientOriginalName();
                $request->file('profile_image')->move(public_path('profile_images'), $imageName);
                $user->profile_image = 'profile_images/' . $imageName;
            }


            if ($request->filled('password')) {
                $user->user_password = Hash::make($validated['password']);
            }

            $user->save();

            return redirect()->route('user.profile')->with('success', 'Profile updated successfully.');
        } catch (\Exception $e) {
            return back()->withErrors(['update_error' => 'Something went wrong. Please try again.']);
        }
    }


    // view
    public function index()
    {
        return view('user.index'); // Create this Blade view
    }
     public function dashboard()
    {
        $user = Auth::user();  // Get the currently logged-in user
        // $company = $user->company;  // Assuming the user has a relationship with the company
        // $points = $user->points;  // Assuming points is a column in the users table
        return view('user.dashboard'); // Create this Blade view
    }

    public function history()
    {
        $user = auth()->guard('user')->user();

        $redemptions = Redemption::with('reward')
            ->where('user_id', $user->user_id)
            ->get();

        $orders = Order::where('user_id', $user->user_id)->get();

        $history = collect();

        foreach ($redemptions as $redemption) {
            $points = ($redemption->status === 'rejected') 
                ? $redemption->point_spent  // return points as +
                : -$redemption->point_spent; // deduct as -

            $history->push([
                'timestamp' => $redemption->created_at,
                'title' => $redemption->reward->reward_name ?? 'Reward',
                'type' => 'redeem',
                'points' => $points,
                'status' => $redemption->status,
            ]);
        }

        foreach ($orders as $order) {
            $history->push([
                'timestamp' => $order->created_at,
                'title' => 'Order Purchase',
                'type' => 'earn',
                'points' => $order->points_awarded,
                'status' => 'earned',
            ]);
        }

        $sortedHistory = $history->sortByDesc('timestamp')->values();

        return view('user.history', ['history' => $sortedHistory]);
    }

    public function logout(Request $request)
    {
        Auth::guard('user')->logout();

        // Invalidate and regenerate session
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function redeem()
    {
        return view('user.redeem');
    }

    public function profile()
    {
        $user = Auth::guard('user')->user(); // ✅ explicitly use 'user' guard

        if (!$user) {
            return redirect()->route('login'); // fallback
        }

        $user->load('company'); // ✅ now it's safe to call
        return view('user.profile', compact('user'));
    }



    public function redeemReward(Request $request)
    {
        $request->validate([
            'reward_id' => 'required|exists:rewards,reward_id', // <-- fix validation
        ]);

        $user = auth()->guard('user')->user();

        $reward = \App\Models\Reward::where('reward_id', $request->reward_id)->firstOrFail(); // <-- fix lookup

        if ($user->points < $reward->point_required) {
            return response()->json(['status' => 'error', 'message' => 'Not enough points']);
        }

        $user->points -= $reward->point_required;
        $user->save();

        \App\Models\Redemption::create([
            'user_id' => $user->user_id,
            'reward_id' => $reward->reward_id, // <-- fix reference
            'point_spent' => $reward->point_required,
            'status' => 'pending',
            'created_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'message' => 'Reward redemption submitted. Awaiting staff approval.']);
    }
    public function redirectToGoogle()
    {
        return Socialite::driver('google')->redirect();
    }

    public function handleGoogleCallback()
    {
        $googleUser = Socialite::driver('google')->stateless()->user();

        // Create or update user
        $user = User::updateOrCreate(
            ['user_email' => $googleUser->getEmail()],
            [
                'user_name' => $googleUser->getName(),
                'google_id' => $googleUser->getId(),
                'avatar' => $googleUser->getAvatar(),
                'user_password' => Hash::make(Str::random(12)),
            ]
        );

        Auth::guard('user')->login($user);


        // If user has no company, ask them to select one
        // if (!$user->company_id) {
        //     return redirect()->route('select.company');
        // }

        return redirect('/dashboard'); // or your dashboard
    }


}
