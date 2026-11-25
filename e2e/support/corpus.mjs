/**
 * Test mail for the e2e suite and the search-by-meaning check. Every sender
 * is fictional (example.* domains); nothing here is ever sent, it is stored
 * straight into the test mailbox with Email/set.
 *
 * Topics come in small groups worded differently, so a query such as
 * "travel plans" has to find a flight booking that never says "travel".
 */
export const topics = [
	{ from: ['Skyway Airlines', 'bookings@skyway.example.com'], subject: 'Your booking LOS-LHR is confirmed', body: 'Thank you for flying with us. Flight SW 412 departs Lagos Murtala Muhammed at 23:15 on 14 December and lands at London Heathrow at 05:40. Seat 23A. Baggage allowance two pieces of 23 kg. Online check-in opens 24 hours before departure.' },
	{ from: ['Skyway Airlines', 'checkin@skyway.example.com'], subject: 'Check-in is open for SW 412', body: 'Your boarding pass is ready. Please be at the gate 45 minutes before departure. Gate information appears on the screens in the terminal.' },
	{ from: ['Harbour View Hotel', 'reservations@harbourview.example.org'], subject: 'Reservation 88213: three nights from 15 December', body: 'We look forward to welcoming you. Your deluxe double room is reserved for three nights, breakfast included. Check-in from 15:00. Free cancellation until 48 hours before arrival.' },
	{ from: ['City Power', 'billing@citypower.example.net'], subject: 'Your November electricity bill', body: 'Your bill for November is NGN 48,230. Payment is due by 5 December. Pay through the app or at any bank branch. Meter reading: 18842 kWh.' },
	{ from: ['City Power', 'billing@citypower.example.net'], subject: 'Reminder: payment overdue', body: 'We have not received payment for your last bill. To avoid disconnection please settle the outstanding balance of NGN 48,230 within seven days.' },
	{ from: ['Kemi Adeyemi', 'kemi.adeyemi@example.com'], subject: 'Invoice 2026-114 for the website redesign', body: 'Hi, attached is the invoice for the second milestone of the redesign. Bank details are on the invoice. Thanks for the quick feedback on the mock-ups!' },
	{ from: ['Lakeside Clinic', 'appointments@lakesideclinic.example.org'], subject: 'Appointment on Thursday at 10:30', body: 'This is a reminder of your appointment with Dr Okafor on Thursday at 10:30. Please arrive 15 minutes early and bring your previous prescriptions. Fasting is required for the blood test.' },
	{ from: ['Lakeside Clinic', 'results@lakesideclinic.example.org'], subject: 'Your laboratory results are ready', body: 'Your blood count and cholesterol results are now available in the patient portal. Dr Okafor has reviewed them and found nothing of concern.' },
	{ from: ['Greenfield School', 'office@greenfield.example.edu'], subject: 'Parents and teachers meeting next Tuesday', body: 'Dear parents, the termly meeting takes place on Tuesday at 4 pm in the main hall. We will discuss the end-of-term examinations, the sports day and the new library.' },
	{ from: ['Greenfield School', 'office@greenfield.example.edu'], subject: 'Report cards for Year 4', body: 'Report cards for the first term are ready. Tobi did very well in mathematics and science; reading at home every evening will help with English.' },
	{ from: ['Northwind Recruiting', 'talent@northwind.example.com'], subject: 'Interview invitation: Senior Engineer', body: 'Thank you for applying. We would like to invite you to a video interview with the platform team next Wednesday. The conversation will take about an hour and includes a short system design exercise.' },
	{ from: ['Northwind Recruiting', 'talent@northwind.example.com'], subject: 'Offer letter', body: 'We are delighted to offer you the position. Please find the contract terms, salary and start date below. Let us know if you have any questions before signing.' },
	{ from: ['Ade Motors', 'service@ademotors.example.net'], subject: 'Quote for your Corolla', body: 'We inspected the car. The brake pads and the front discs need replacing, and the timing belt is close to its interval. Parts and labour come to NGN 185,000. The work takes one day.' },
	{ from: ['Ada Nwosu', 'ada.nwosu@example.org'], subject: "Tolu's birthday party on Saturday!", body: "We are throwing a surprise party for Tolu at our place on Saturday from 6 pm. Bring a dish if you can, there will be music and cake. Please don't tell her!" },
	{ from: ['Ada Nwosu', 'ada.nwosu@example.org'], subject: 'Re: party details', body: 'Great that you can make it. Parking is behind the house. We still need someone to bring drinks.' },
	{ from: ['Accounts Team', 'no-reply@accounts.example.com'], subject: 'New sign-in from Chrome on Windows', body: 'We noticed a new sign-in to your account from Chrome on Windows near Abuja. If this was you, there is nothing to do. If not, change your password now and turn on two-step verification.' },
	{ from: ['Accounts Team', 'no-reply@accounts.example.com'], subject: 'Password reset requested', body: 'Someone asked to reset the password for your account. The link below is valid for 30 minutes. If you did not ask for this, ignore this message.' },
	{ from: ['Kitchen Notes', 'letters@kitchennotes.example.com'], subject: 'This week: jollof rice three ways', body: 'Smoky party jollof, a quick weeknight version and a coconut variation. Plus how to get the perfect bottom-of-the-pot crust without burning it.', html: true },
	{ from: ['Kitchen Notes', 'letters@kitchennotes.example.com'], subject: 'Soups for the rainy season', body: 'Egusi, okra and a light pepper soup with fish. Each recipe serves four and keeps well in the fridge for three days.', html: true },
	{ from: ['Mr Bello', 'bello.properties@example.net'], subject: 'Rent for January', body: 'Good afternoon. A reminder that the rent for the flat is due on the first of January. The plumber will also come on Monday to fix the kitchen sink.' },
	{ from: ['SwiftParcel', 'tracking@swiftparcel.example.com'], subject: 'Your parcel is out for delivery', body: 'Good news: parcel SP-55120983 is on the van today. Expected between 12:00 and 16:00. The courier will call when nearby.' },
	{ from: ['SwiftParcel', 'tracking@swiftparcel.example.com'], subject: 'Delivered: SP-55120983', body: 'Your parcel was handed to the security desk at 14:12. Signed by: Musa.' },
	{ from: ['Stadium Box Office', 'tickets@stadium.example.org'], subject: 'Your tickets: Super Eagles vs Black Stars', body: 'Block C, row 12, seats 4 and 5. Gates open two hours before kick-off. Show the QR code at the turnstile.' },
	{ from: ['MedConf 2027', 'programme@medconf.example.org'], subject: 'Your talk has been accepted', body: 'Congratulations, your abstract on handheld echocardiography screening was accepted for an oral presentation of 12 minutes in the cardiology session.' },
	{ from: ['FitLife Gym', 'members@fitlife.example.com'], subject: 'Your membership renews next week', body: 'Your annual plan renews on 1 December. New this year: early-morning spin classes and a second weights room.' },
	{ from: ['Chidi Eze', 'chidi.eze@example.com'], subject: 'Notes from Monday', body: 'Here are my notes from the planning meeting. Main decisions: ship the beta in January, move the design review to Thursdays, and hire one more support person.' },
	{ from: ['Chidi Eze', 'chidi.eze@example.com'], subject: 'Re: Notes from Monday', body: 'One correction: the design review is on Wednesdays, not Thursdays. Everything else stands.' },
]

/** Bulk filler so the list has real length: newsletters and notifications. */
export function filler(n) {
	const kinds = [
		['Daily Brief', 'news@dailybrief.example.com', 'Morning headlines', 'Markets opened higher, the central bank kept rates unchanged and the weather turns cooler later in the week.'],
		['Code Host', 'notifications@codehost.example.com', 'New comment on pull request', 'A reviewer left a comment: please add a test for the empty mailbox case before merging.'],
		['Shop Online', 'deals@shoponline.example.com', 'Weekend offers', 'Up to 30 percent off kitchen appliances and free delivery on orders over NGN 20,000.'],
		['Calendar', 'calendar@example.org', 'Reminder: weekly sync', 'Weekly sync starts in 15 minutes. Agenda: roadmap, hiring, incidents.'],
		['Bank', 'alerts@bank.example.net', 'Debit alert', 'A debit of NGN 12,500 was made on your account at a supermarket. Available balance updated.'],
	]
	return Array.from({ length: n }, (_, i) => {
		const [name, email, subject, body] = kinds[i % kinds.length]
		return { from: [name, email], subject: `${subject} #${Math.floor(i / kinds.length) + 1}`, body, filler: true }
	})
}

/** The third mailbox's own mail, for the multi-account tests. */
export const thirdMailbox = [
	{ from: ['Rosa Lindqvist', 'rosa@neighbours.example.org'], subject: 'Garden party on Saturday', body: 'We are having people over in the garden on Saturday afternoon. Bring a salad if you like; the barbecue starts at four and the children can play on the lawn.' },
	{ from: ['Allotment Society', 'secretary@allotments.example.org'], subject: 'Plot 14 renewal', body: 'Your allotment plot is due for renewal. The annual fee is unchanged. Compost deliveries resume in March.' },
	{ from: ['Book Club', 'hello@bookclub.example.net'], subject: 'Next month we read The Fishermen', body: 'Our next meeting is on the last Thursday of the month. Copies are at the library desk.' },
]

/** The second mailbox's own mail, so the multi-account tests do not depend on other specs. */
export const secondMailbox = [
	{ from: ['Choir Office', 'office@choir.example.org'], subject: 'Rehearsal moved to Wednesday', body: 'This week we rehearse on Wednesday at seven instead of Tuesday. Same hall.' },
]
