<?php
/**
 * Every quiz the site offers: its questions, results, tips and page. class-quiz.php runs them.
 *
 * Three kinds:
 * - score:   each question's answers are worth 2, 1 and 0 points, in that order; the total picks the result and
 *            each 0-point answer adds that question's tip.
 * - list:    'when' says which answers put each item on the list.
 * - stage:   the first question says how far along they are; each later question is a task, "due" by a stage.
 *
 * A quiz can end with a "check all that fit" question. Each box is array( kind, label, tip heading, tip text ):
 * 'flag' gives result d, 'cap' keeps the result from being a, 'buyer' offers the buyer guide, 'note' only adds
 * its tip, 'none' clears the others. A box without a tip is never sent to the site.
 *
 * 'part' is the heading a quiz sits under on the quizzes page. 'review' keeps it off that page until an admin ticks
 * it under Settings, for wording an attorney should see first. 'slug' was its own page's address in 0.45.0 and now
 * leads to the quizzes page.
 *
 * Nothing names a market. A quiz about one state's law has 'state' and is offered only where the site's
 * service area is that state. {name} in a tip is a link from Quiz::link_labels().
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Quiz_Library {

	/** @return array Quiz key => definition. */
	public static function all() {
		return array(
			'myself'      => self::myself(),
			'timing'      => self::timing(),
			'price'       => self::price(),
			'ready'       => self::ready(),
			'buyer'       => self::buyer(),
			'offer'       => self::offer(),
			'disclosures' => self::disclosures(),
			'closing'     => self::closing(),
		);
	}

	private static function none() {
		return array( 'none', __( 'None of these', 'dos-fsbo-core' ) );
	}

	private static function small_print() {
		return __( 'This quiz is general information. It is not legal, tax or real estate advice, and it does not predict whether or when your home will sell.', 'dos-fsbo-core' );
	}

	/** "Can I do this myself?" */
	private static function myself() {
		$state = Fields::service_area()['state'];
		$legal = isset( Dashboard::STATE_NAMES[ $state ] )
			/* translators: %s: state name. */
			? sprintf( __( 'Selling your own home is legal in %s, and plenty of owners do it well.', 'dos-fsbo-core' ), Dashboard::STATE_NAMES[ $state ] )
			: __( 'Selling your own home is legal, and plenty of owners do it well.', 'dos-fsbo-core' );
		return array(
			'title'     => __( 'Can I Do This Myself?', 'dos-fsbo-core' ),
			'slug'      => 'can-i-do-this-myself',
			'part'      => 'list',
			'blurb'     => __( 'See which parts of the sale you are ready for and which need a plan.', 'dos-fsbo-core' ),
			'intro'     => $legal . ' ' . __( 'It also takes time, some paperwork and a few firm conversations. Answer 11 quick questions to see which parts you are ready for and which parts need a plan. It takes about two minutes, and you see your result right away.', 'dos-fsbo-core' ),
			'mode'      => 'score',
			'a'         => 15,
			'b'         => 8,
			'questions' => array(
				1  => array( __( 'How much time can you give the sale each week?', 'dos-fsbo-core' ), array( __( 'Several hours, most weeks', 'dos-fsbo-core' ), __( 'A few hours, with some busy weeks', 'dos-fsbo-core' ), __( 'Very little', 'dos-fsbo-core' ) ) ),
				2  => array( __( 'How did you arrive at your price?', 'dos-fsbo-core' ), array( __( 'I compared recent sold homes like mine', 'dos-fsbo-core' ), __( 'I have an online estimate', 'dos-fsbo-core' ), __( 'I have not worked it out', 'dos-fsbo-core' ) ) ),
				3  => array( __( 'Can you show the home on short notice?', 'dos-fsbo-core' ), array( __( 'Yes, most evenings and weekends', 'dos-fsbo-core' ), __( 'Only at set times', 'dos-fsbo-core' ), __( 'Rarely', 'dos-fsbo-core' ) ) ),
				4  => array( __( 'A buyer offers far less than you want. What do you do?', 'dos-fsbo-core' ), array( __( 'Stay calm and counter', 'dos-fsbo-core' ), __( 'Need a day and some advice', 'dos-fsbo-core' ), __( 'Dread it or take it personally', 'dos-fsbo-core' ) ) ),
				5  => array( __( 'How are you with forms and deadlines?', 'dos-fsbo-core' ), array( __( 'I read everything and track dates', 'dos-fsbo-core' ), __( 'Fine with a checklist', 'dos-fsbo-core' ), __( 'I put them off', 'dos-fsbo-core' ) ) ),
				6  => array( __( 'Is the home ready to be seen?', 'dos-fsbo-core' ), array( __( 'Clean, decluttered, small repairs done', 'dos-fsbo-core' ), __( 'Close, a few weekends left', 'dos-fsbo-core' ), __( 'It needs a lot of work', 'dos-fsbo-core' ) ) ),
				7  => array( __( 'Do you have good photos?', 'dos-fsbo-core' ), array( __( 'Yes, bright and recent, every room', 'dos-fsbo-core' ), __( 'I can take them this week', 'dos-fsbo-core' ), __( 'No, and I am not sure how', 'dos-fsbo-core' ) ) ),
				8  => array( __( 'When do you need to be sold?', 'dos-fsbo-core' ), array( __( 'My dates are flexible', 'dos-fsbo-core' ), __( 'Within about three to six months', 'dos-fsbo-core' ), __( 'As soon as possible', 'dos-fsbo-core' ) ) ),
				9  => array( __( 'Do you know what you would keep after closing?', 'dos-fsbo-core' ), array( __( 'Yes, I have run the numbers', 'dos-fsbo-core' ), __( 'Roughly', 'dos-fsbo-core' ), __( 'No', 'dos-fsbo-core' ) ) ),
				10 => array( __( 'Who will review the contract before you sign?', 'dos-fsbo-core' ), array( __( 'I have an attorney or agent lined up', 'dos-fsbo-core' ), __( 'I know I need one', 'dos-fsbo-core' ), __( 'I planned to do it alone', 'dos-fsbo-core' ) ) ),
			),
			'items'     => array(
				1  => array( __( 'Time', 'dos-fsbo-core' ), __( 'Line up one person who can cover calls and showings when you cannot.', 'dos-fsbo-core' ) ),
				2  => array( __( 'Price', 'dos-fsbo-core' ), __( 'Start with {price} and the {value}. Both are starting points, not appraisals.', 'dos-fsbo-core' ) ),
				3  => array( __( 'Showings', 'dos-fsbo-core' ), __( 'Pick two fixed windows a week and put them in your listing.', 'dos-fsbo-core' ) ),
				4  => array( __( 'Negotiating', 'dos-fsbo-core' ), __( 'Write down your lowest price and your repair limit now, while nobody is waiting for an answer.', 'dos-fsbo-core' ) ),
				5  => array( __( 'Paperwork', 'dos-fsbo-core' ), __( 'Work from the {paperwork} and put each deadline on your calendar the day you learn it.', 'dos-fsbo-core' ) ),
				6  => array( __( 'Condition', 'dos-fsbo-core' ), __( 'Fix what is broken and clean what is dirty before you think about upgrades.', 'dos-fsbo-core' ) ),
				7  => array( __( 'Photos', 'dos-fsbo-core' ), __( 'Shoot in daylight with the lights on and the counters clear, or price a photographer.', 'dos-fsbo-core' ) ),
				8  => array( __( 'Speed', 'dos-fsbo-core' ), __( 'A tight deadline weakens your position. Get your price, photos and disclosures done before you list.', 'dos-fsbo-core' ) ),
				9  => array( __( 'Net proceeds', 'dos-fsbo-core' ), __( 'Run your price through the calculator on {resources}.', 'dos-fsbo-core' ) ),
				10 => array( __( 'Contract review', 'dos-fsbo-core' ), __( 'Choose your reviewer before you list. {attorney} explains how to find one.', 'dos-fsbo-core' ) ),
			),
			'boxes'     => array(
				__( 'Do any of these apply? Check all that fit.', 'dos-fsbo-core' ),
				array(
					array( 'flag', __( 'The home was inherited, or is in a trust or probate', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'The sale is part of a divorce or separation', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'A tenant lives there', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'There is a lien, a missed mortgage payment or a notice of default', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'Another owner has not agreed to sell', 'dos-fsbo-core' ) ),
					array( 'buyer', __( 'I already have a buyer', 'dos-fsbo-core' ) ),
					self::none(),
				),
			),
			'list'      => __( 'Your prep list', 'dos-fsbo-core' ),
			'email'     => __( 'Want your prep list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'You Are Ready to Start', 'dos-fsbo-core' ), __( 'You have the time, the numbers and the patience for this. Your next job is a listing that answers buyers\' questions before they ask. Have your disclosures started and your contract reviewer chosen before the first offer comes in.', 'dos-fsbo-core' ), array( 'list' ) ),
				'b' => array( __( 'You Can Do This With Some Help', 'dos-fsbo-core' ), __( 'You can handle most of this sale yourself. The tips below show the parts to plan for or hand off. You can hire help for one task, such as a contract review, and keep the rest.', 'dos-fsbo-core' ), array( 'list' ), 'options' ),
				'c' => array( __( 'Get Set Up Before You List', 'dos-fsbo-core' ), __( 'Listing today would put you under pressure. A few weeks of preparation will help more than an early start. Work through the tips below, then take the quiz again. If your time is short and will stay short, compare what a full service agent would take off your plate.', 'dos-fsbo-core' ), array( 'email' ), 'options' ),
				'd' => array( __( 'Talk to an Attorney First', 'dos-fsbo-core' ), __( 'Your answers point to something that can affect who may sign, when you can sell or what you must tell a buyer. You may still be able to sell on your own. Get legal advice before you list or sign anything.', 'dos-fsbo-core' ), array( 'attorney' ) ),
			),
			'small'     => self::small_print(),
		);
	}

	private static function timing() {
		return array(
			'title'     => __( 'Should I Sell Now or Wait?', 'dos-fsbo-core' ),
			'slug'      => 'should-i-sell-now-or-wait',
			'part'      => 'list',
			'blurb'     => __( 'Weigh your reason, your numbers and where you would go next.', 'dos-fsbo-core' ),
			'intro'     => __( 'The right time to sell depends more on your own plans and numbers than on the season. Answer nine quick questions to see whether to go ahead, prepare first or hold off. You see your result right away.', 'dos-fsbo-core' ),
			'mode'      => 'score',
			'a'         => 12,
			'b'         => 7,
			'questions' => array(
				1 => array( __( 'Why are you thinking about selling?', 'dos-fsbo-core' ), array( __( 'A change I am sure about, such as a job, family or space', 'dos-fsbo-core' ), __( 'I would like to, but nothing is pushing me', 'dos-fsbo-core' ), __( 'I am only curious', 'dos-fsbo-core' ) ) ),
				2 => array( __( 'Where would you live next?', 'dos-fsbo-core' ), array( __( 'I have a place or a clear plan', 'dos-fsbo-core' ), __( 'I have a few ideas', 'dos-fsbo-core' ), __( 'I have not worked that out', 'dos-fsbo-core' ) ) ),
				3 => array( __( 'Do you know what your home might sell for?', 'dos-fsbo-core' ), array( __( 'Yes, from recent sales of similar homes', 'dos-fsbo-core' ), __( 'I have an online estimate', 'dos-fsbo-core' ), __( 'No', 'dos-fsbo-core' ) ) ),
				4 => array( __( 'Do you know what you would keep after the loan and selling costs?', 'dos-fsbo-core' ), array( __( 'Yes, I have run the numbers', 'dos-fsbo-core' ), __( 'Roughly', 'dos-fsbo-core' ), __( 'No', 'dos-fsbo-core' ) ) ),
				5 => array( __( 'Can you afford the next place at today\'s prices and rates?', 'dos-fsbo-core' ), array( __( 'Yes, I have checked', 'dos-fsbo-core' ), __( 'I think so', 'dos-fsbo-core' ), __( 'I have not checked', 'dos-fsbo-core' ) ) ),
				6 => array( __( 'What shape is the home in?', 'dos-fsbo-core' ), array( __( 'Ready to show', 'dos-fsbo-core' ), __( 'It needs a few weekends', 'dos-fsbo-core' ), __( 'It needs major work', 'dos-fsbo-core' ) ) ),
				7 => array( __( 'How much time do you have over the next three months?', 'dos-fsbo-core' ), array( __( 'Several hours a week', 'dos-fsbo-core' ), __( 'A few hours, with some busy weeks', 'dos-fsbo-core' ), __( 'Very little', 'dos-fsbo-core' ) ) ),
				8 => array( __( 'What if the sale took longer than you hoped?', 'dos-fsbo-core' ), array( __( 'I could wait for the right offer', 'dos-fsbo-core' ), __( 'It would be tight', 'dos-fsbo-core' ), __( 'I could not keep paying for the home', 'dos-fsbo-core' ) ) ),
			),
			'items'     => array(
				1 => array( __( 'Your reason', 'dos-fsbo-core' ), __( 'Write down why you would sell and what you want the move to change. If the list is short, waiting costs you little.', 'dos-fsbo-core' ) ),
				2 => array( __( 'Your next home', 'dos-fsbo-core' ), __( 'Price two or three real options, including renting for a while, before you list.', 'dos-fsbo-core' ) ),
				3 => array( __( 'Value', 'dos-fsbo-core' ), __( 'Start with the {value} and {price}. Both are starting points, not appraisals.', 'dos-fsbo-core' ) ),
				4 => array( __( 'Net proceeds', 'dos-fsbo-core' ), __( 'Run a likely sale price through the calculator on {resources}.', 'dos-fsbo-core' ) ),
				5 => array( __( 'Your next payment', 'dos-fsbo-core' ), __( 'Ask a lender for a payment estimate on the next home, then compare it with what you pay now.', 'dos-fsbo-core' ) ),
				6 => array( __( 'Condition', 'dos-fsbo-core' ), __( 'List the repairs a buyer would notice first and get prices for them. You may decide to fix some and price in the rest.', 'dos-fsbo-core' ) ),
				7 => array( __( 'Time', 'dos-fsbo-core' ), __( 'Pick a season when you can answer calls and show the home, or line up someone who can cover for you.', 'dos-fsbo-core' ) ),
				8 => array( __( 'Cushion', 'dos-fsbo-core' ), __( 'Work out how many months you could carry the home while it is for sale. A thin cushion can push you into a low offer.', 'dos-fsbo-core' ) ),
			),
			'boxes'     => array(
				__( 'Do any of these apply? Check all that fit.', 'dos-fsbo-core' ),
				array(
					array( 'flag', __( 'I have missed a mortgage payment or received a notice of default', 'dos-fsbo-core' ), __( 'Missed payments', 'dos-fsbo-core' ), __( 'Call your loan servicer and a HUD-approved housing counselor now. Your choices can narrow as time passes.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'I may owe more than the home is worth', 'dos-fsbo-core' ), __( 'Owing more than the value', 'dos-fsbo-core' ), __( 'Get legal advice before you list. If the sale would not cover your loans, you may need your lender\'s approval.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'I have owned or lived in the home for less than two of the past five years', 'dos-fsbo-core' ), __( 'Taxes', 'dos-fsbo-core' ), __( 'Ask a tax professional what a sale would cost you. The federal tax break on a home sale generally requires owning and living in the home for two of the five years before the sale.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'My mortgage rate is well below today\'s rates', 'dos-fsbo-core' ), __( 'Your current rate', 'dos-fsbo-core' ), __( 'Compare the full monthly cost of the next home with this one. Giving up a low rate is a real cost of moving.', 'dos-fsbo-core' ) ),
					self::none(),
				),
			),
			'list'      => __( 'What to work on', 'dos-fsbo-core' ),
			'email'     => __( 'Want this list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'Selling Now Could Work', 'dos-fsbo-core' ), __( 'You have a clear reason, a plan for what comes next and a good grip on the numbers. Your next step is getting the home and the listing ready.', 'dos-fsbo-core' ), array( 'quiz_ready', 'list' ), 'value' ),
				'b' => array( __( 'Prepare First, Then List', 'dos-fsbo-core' ), __( 'Selling looks reasonable, but a few loose ends could cost you money or sleep. Close the gaps below, then set a date to list.', 'dos-fsbo-core' ), array( 'value' ), 'quiz_ready' ),
				'c' => array( __( 'Waiting May Serve You Better', 'dos-fsbo-core' ), __( 'Too much is still unknown to list with confidence. Waiting is a decision too, and you can use the time to work through the list below. Take the quiz again when your plans change.', 'dos-fsbo-core' ), array( 'value' ) ),
				'd' => array( __( 'Get Advice Before You Decide', 'dos-fsbo-core' ), __( 'Your loan situation can change what you are able to do and how quickly. Talk to your loan servicer and an attorney before you list or sign anything.', 'dos-fsbo-core' ), array( 'attorney' ) ),
			),
			'small'     => self::small_print(),
		);
	}

	private static function price() {
		return array(
			'title'     => __( 'Is My Asking Price Realistic?', 'dos-fsbo-core' ),
			'slug'      => 'is-my-asking-price-realistic',
			'part'      => 'list',
			'blurb'     => __( 'Check how well your number would hold up with buyers.', 'dos-fsbo-core' ),
			'intro'     => __( 'Buyers compare your price with what similar homes sold for. Answer 10 quick questions to see how well your number would hold up. The quiz checks how you got your price. It does not estimate your home\'s value.', 'dos-fsbo-core' ),
			'mode'      => 'score',
			'a'         => 14,
			'b'         => 8,
			'questions' => array(
				1 => array( __( 'Where did your price come from?', 'dos-fsbo-core' ), array( __( 'Recent sales of similar homes', 'dos-fsbo-core' ), __( 'An online estimate', 'dos-fsbo-core' ), __( 'A number I need or hope to get', 'dos-fsbo-core' ) ) ),
				2 => array( __( 'How many similar sold homes did you compare?', 'dos-fsbo-core' ), array( __( 'Three or more', 'dos-fsbo-core' ), __( 'One or two', 'dos-fsbo-core' ), __( 'None', 'dos-fsbo-core' ) ) ),
				3 => array( __( 'How recent were those sales?', 'dos-fsbo-core' ), array( __( 'Within about three months', 'dos-fsbo-core' ), __( 'Within about six months', 'dos-fsbo-core' ), __( 'Older, or I am not sure', 'dos-fsbo-core' ) ) ),
				4 => array( __( 'How much like your home were they?', 'dos-fsbo-core' ), array( __( 'Same area, type and similar size', 'dos-fsbo-core' ), __( 'Alike in some ways', 'dos-fsbo-core' ), __( 'Quite different, or I am not sure', 'dos-fsbo-core' ) ) ),
				5 => array( __( 'Did you adjust for condition, lot and upgrades?', 'dos-fsbo-core' ), array( __( 'Yes, up and down', 'dos-fsbo-core' ), __( 'A little', 'dos-fsbo-core' ), __( 'No', 'dos-fsbo-core' ) ) ),
				6 => array( __( 'Do you know what else is for sale near you?', 'dos-fsbo-core' ), array( __( 'Yes, and at what price', 'dos-fsbo-core' ), __( 'I have seen a few', 'dos-fsbo-core' ), __( 'I have not looked', 'dos-fsbo-core' ) ) ),
				7 => array( __( 'Where does your price sit next to those sold homes?', 'dos-fsbo-core' ), array( __( 'Inside their range', 'dos-fsbo-core' ), __( 'A little above, for a reason I can explain', 'dos-fsbo-core' ), __( 'Well above, or I do not know', 'dos-fsbo-core' ) ) ),
				8 => array( __( 'What if the buyer\'s appraisal comes in lower?', 'dos-fsbo-core' ), array( __( 'I know what I would do', 'dos-fsbo-core' ), __( 'I would have to think about it', 'dos-fsbo-core' ), __( 'I had not considered it', 'dos-fsbo-core' ) ) ),
				9 => array( __( 'What if you get few showings in the first weeks?', 'dos-fsbo-core' ), array( __( 'I would review the price on a set date', 'dos-fsbo-core' ), __( 'I would wait and see', 'dos-fsbo-core' ), __( 'I would not change it', 'dos-fsbo-core' ) ) ),
			),
			'items'     => array(
				1 => array( __( 'Starting point', 'dos-fsbo-core' ), __( 'Start from sold homes, not from a hope. {price} walks through it.', 'dos-fsbo-core' ) ),
				2 => array( __( 'Sold homes', 'dos-fsbo-core' ), __( 'Find at least three similar homes that sold nearby. The {value} can give you a first look.', 'dos-fsbo-core' ) ),
				3 => array( __( 'Dates', 'dos-fsbo-core' ), __( 'Use the newest sales you can find. Older ones may reflect a different market.', 'dos-fsbo-core' ) ),
				4 => array( __( 'Similarity', 'dos-fsbo-core' ), __( 'Compare homes of the same type, close in size, bedrooms and location. Drop the ones that need a long explanation.', 'dos-fsbo-core' ) ),
				5 => array( __( 'Adjustments', 'dos-fsbo-core' ), __( 'Add for what your home has and the sold home lacked. Subtract for the opposite, including repairs.', 'dos-fsbo-core' ) ),
				6 => array( __( 'Competition', 'dos-fsbo-core' ), __( 'Look at every similar home for sale near you this week. Buyers will see them the same day they see yours.', 'dos-fsbo-core' ) ),
				7 => array( __( 'Range', 'dos-fsbo-core' ), __( 'If you are above the range, write down the reason in one sentence. If you cannot, move the price closer.', 'dos-fsbo-core' ) ),
				8 => array( __( 'Appraisal', 'dos-fsbo-core' ), __( 'A lender may not finance a price the appraisal does not support. Decide now whether you would lower the price, split the gap or let the buyer go.', 'dos-fsbo-core' ) ),
				9 => array( __( 'Review date', 'dos-fsbo-core' ), __( 'Put a price review on your calendar for two to three weeks after you list, and let showings and offers guide it.', 'dos-fsbo-core' ) ),
			),
			'boxes'     => array(
				__( 'Did any of these shape your price? Check all that fit.', 'dos-fsbo-core' ),
				array(
					array( 'cap', __( 'What I still owe', 'dos-fsbo-core' ), __( 'What you owe', 'dos-fsbo-core' ), __( 'Your loan balance affects what you keep. It does not change what a buyer will pay.', 'dos-fsbo-core' ) ),
					array( 'cap', __( 'What I spent on improvements', 'dos-fsbo-core' ), __( 'What you spent', 'dos-fsbo-core' ), __( 'Buyers pay for how the home compares today. Many projects return less than they cost.', 'dos-fsbo-core' ) ),
					array( 'cap', __( 'A neighbor\'s asking price', 'dos-fsbo-core' ), __( 'Asking prices', 'dos-fsbo-core' ), __( 'An asking price is only a hope until the home sells. Wait for the sold price or leave it out.', 'dos-fsbo-core' ) ),
					array( 'cap', __( 'What I need for my next home', 'dos-fsbo-core' ), __( 'What you need', 'dos-fsbo-core' ), __( 'Work out your next budget from a realistic sale price, not the other way around.', 'dos-fsbo-core' ) ),
					array( 'cap', __( 'The highest of several estimates', 'dos-fsbo-core' ), __( 'The highest estimate', 'dos-fsbo-core' ), __( 'Write down the full range of estimates and ask why they differ. The top number alone tells you little.', 'dos-fsbo-core' ) ),
					self::none(),
				),
			),
			'list'      => __( 'How to firm up your price', 'dos-fsbo-core' ),
			'email'     => __( 'Want this list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'Your Price Has Good Support', 'dos-fsbo-core' ), __( 'You built your number from sold homes and you have a plan if the market disagrees. Keep your notes. They will help when a buyer asks how you got there.', 'dos-fsbo-core' ), array( 'list' ), 'quiz_ready' ),
				'b' => array( __( 'Your Price Needs Another Look', 'dos-fsbo-core' ), __( 'Part of your number is well supported and part of it is not. Work through the points below before you list, because the first weeks tend to draw the most attention.', 'dos-fsbo-core' ), array( 'value' ), 'price' ),
				'c' => array( __( 'Your Price Is Still a Guess', 'dos-fsbo-core' ), __( 'You may be close, but you do not have enough behind the number yet. An hour with recent sales will tell you more than any opinion.', 'dos-fsbo-core' ), array( 'value' ), 'price' ),
			),
			'small'     => __( 'This quiz is general information. It is not an appraisal or real estate advice, and it does not predict what your home will sell for.', 'dos-fsbo-core' ),
		);
	}

	private static function ready() {
		return array(
			'title'     => __( 'Is My Home Ready to List?', 'dos-fsbo-core' ),
			'slug'      => 'is-my-home-ready-to-list',
			'part'      => 'list',
			'blurb'     => __( 'Get a short to-do list before your listing goes up.', 'dos-fsbo-core' ),
			'intro'     => __( 'A listing gets its best look when it is new, so it pays to be ready on day one. Answer 10 quick questions and get a short to-do list. You see your result right away.', 'dos-fsbo-core' ),
			'mode'      => 'score',
			'a'         => 15,
			'b'         => 8,
			'questions' => array(
				1  => array( __( 'Are the small repairs done?', 'dos-fsbo-core' ), array( __( 'Yes, everything I know of', 'dos-fsbo-core' ), __( 'A few are left', 'dos-fsbo-core' ), __( 'I have not started', 'dos-fsbo-core' ) ) ),
				2  => array( __( 'Is the home clean and decluttered?', 'dos-fsbo-core' ), array( __( 'Yes, I could show it tomorrow', 'dos-fsbo-core' ), __( 'Most rooms', 'dos-fsbo-core' ), __( 'Not yet', 'dos-fsbo-core' ) ) ),
				3  => array( __( 'How does it look from the street?', 'dos-fsbo-core' ), array( __( 'Tidy and cared for', 'dos-fsbo-core' ), __( 'It needs an afternoon', 'dos-fsbo-core' ), __( 'It needs real work', 'dos-fsbo-core' ) ) ),
				4  => array( __( 'Do you have listing photos?', 'dos-fsbo-core' ), array( __( 'Yes, bright and recent, every room', 'dos-fsbo-core' ), __( 'Some, or older ones', 'dos-fsbo-core' ), __( 'No', 'dos-fsbo-core' ) ) ),
				5  => array( __( 'Have you checked your home\'s facts?', 'dos-fsbo-core' ), array( __( 'Yes, size, rooms and year match the records', 'dos-fsbo-core' ), __( 'I know them, but have not checked', 'dos-fsbo-core' ), __( 'I am not sure of them', 'dos-fsbo-core' ) ) ),
				6  => array( __( 'Have you set a price?', 'dos-fsbo-core' ), array( __( 'Yes, from recent sold homes', 'dos-fsbo-core' ), __( 'I have a rough number', 'dos-fsbo-core' ), __( 'No', 'dos-fsbo-core' ) ) ),
				7  => array( __( 'Where are you with disclosures?', 'dos-fsbo-core' ), array( __( 'Filled in, or well under way', 'dos-fsbo-core' ), __( 'I know which ones I need', 'dos-fsbo-core' ), __( 'I have not looked', 'dos-fsbo-core' ) ) ),
				8  => array( __( 'When could buyers see the home?', 'dos-fsbo-core' ), array( __( 'I have set times each week', 'dos-fsbo-core' ), __( 'I would work it out as they ask', 'dos-fsbo-core' ), __( 'It would be hard', 'dos-fsbo-core' ) ) ),
				9  => array( __( 'How fast can you answer a buyer?', 'dos-fsbo-core' ), array( __( 'The same day', 'dos-fsbo-core' ), __( 'In a day or two', 'dos-fsbo-core' ), __( 'It depends on the week', 'dos-fsbo-core' ) ) ),
				10 => array( __( 'Who will review an offer with you?', 'dos-fsbo-core' ), array( __( 'I have an attorney or agent lined up', 'dos-fsbo-core' ), __( 'I know I need someone', 'dos-fsbo-core' ), __( 'Nobody yet', 'dos-fsbo-core' ) ) ),
			),
			'items'     => array(
				1  => array( __( 'Repairs', 'dos-fsbo-core' ), __( 'Walk through with a notepad and fix the small things first, such as dripping taps, loose handles, burnt-out bulbs and sticking doors.', 'dos-fsbo-core' ) ),
				2  => array( __( 'Declutter', 'dos-fsbo-core' ), __( 'Clear one room at a time. Pack what you will not need before you move and clean what is left.', 'dos-fsbo-core' ) ),
				3  => array( __( 'Outside', 'dos-fsbo-core' ), __( 'Mow, weed, sweep and clean the front door. That is the first photo most buyers see.', 'dos-fsbo-core' ) ),
				4  => array( __( 'Photos', 'dos-fsbo-core' ), __( 'Shoot every room in daylight with the lights on and the counters clear, or price a photographer.', 'dos-fsbo-core' ) ),
				5  => array( __( 'Facts', 'dos-fsbo-core' ), __( 'Compare your square footage, bedrooms, bathrooms and year built with your county\'s records. Look into any difference before you advertise it.', 'dos-fsbo-core' ) ),
				6  => array( __( 'Price', 'dos-fsbo-core' ), __( 'Compare recent sold homes with {price} and the {value}. Both are starting points, not appraisals.', 'dos-fsbo-core' ) ),
				7  => array( __( 'Disclosures', 'dos-fsbo-core' ), __( 'Start with the {paperwork}. Buyers can ask for these early, and late forms can hold up a sale.', 'dos-fsbo-core' ) ),
				8  => array( __( 'Showings', 'dos-fsbo-core' ), __( 'Choose two fixed windows a week and put them in your listing. Have another adult there when you can.', 'dos-fsbo-core' ) ),
				9  => array( __( 'Replies', 'dos-fsbo-core' ), __( 'Pick two times a day to check messages, and ask someone to cover when you are away.', 'dos-fsbo-core' ) ),
				10 => array( __( 'Offer review', 'dos-fsbo-core' ), __( 'Choose your reviewer before the first offer. {attorney} explains how to find one.', 'dos-fsbo-core' ) ),
			),
			'list'      => __( 'Your to-do list', 'dos-fsbo-core' ),
			'email'     => __( 'Want your to-do list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'You Are Ready to List', 'dos-fsbo-core' ), __( 'The home, the paperwork and your schedule are in good shape. Put your listing up while everything looks its best.', 'dos-fsbo-core' ), array( 'list' ), 'quiz_price' ),
				'b' => array( __( 'You Are Almost There', 'dos-fsbo-core' ), __( 'A few jobs stand between you and a strong first week. You can start your listing now, save it and publish when the list below is done.', 'dos-fsbo-core' ), array( 'list' ), 'quiz_price' ),
				'c' => array( __( 'Give It a Few More Weeks', 'dos-fsbo-core' ), __( 'Listing now would show buyers a home that is not at its best. Work through the list below one item at a time, then take the quiz again.', 'dos-fsbo-core' ), array( 'email' ), 'options' ),
			),
			'small'     => self::small_print(),
		);
	}

	private static function buyer() {
		return array(
			'title'     => __( 'Is This Buyer Serious?', 'dos-fsbo-core' ),
			'slug'      => 'is-this-buyer-serious',
			'part'      => 'offer',
			'blurb'     => __( 'Find out what to ask next after a call or a showing.', 'dos-fsbo-core' ),
			'intro'     => __( 'Take this after a call or a showing. Answer nine quick questions about the buyer\'s money, timing and follow-through, and get a list of what to ask next. Ask every buyer the same questions, and judge the plan, never the person. Fair housing law applies to owners selling their own homes.', 'dos-fsbo-core' ),
			'mode'      => 'score',
			'a'         => 12,
			'b'         => 7,
			'questions' => array(
				1 => array( __( 'Has the buyer shown how they will pay?', 'dos-fsbo-core' ), array( __( 'Yes, a preapproval letter or proof of funds', 'dos-fsbo-core' ), __( 'They said they would send it', 'dos-fsbo-core' ), __( 'No, or they avoided the question', 'dos-fsbo-core' ) ) ),
				2 => array( __( 'Have you checked that letter?', 'dos-fsbo-core' ), array( __( 'Yes, with the lender or bank', 'dos-fsbo-core' ), __( 'I have it but have not checked', 'dos-fsbo-core' ), __( 'There is nothing to check yet', 'dos-fsbo-core' ) ) ),
				3 => array( __( 'When do they want to close?', 'dos-fsbo-core' ), array( __( 'They gave a time that works for me', 'dos-fsbo-core' ), __( 'They were vague', 'dos-fsbo-core' ), __( 'They have no time in mind', 'dos-fsbo-core' ) ) ),
				4 => array( __( 'Do they have to sell another home first?', 'dos-fsbo-core' ), array( __( 'No, or it has already sold', 'dos-fsbo-core' ), __( 'Yes, and it is in escrow', 'dos-fsbo-core' ), __( 'Yes and it has not sold, or I do not know', 'dos-fsbo-core' ) ) ),
				5 => array( __( 'Have they seen the home?', 'dos-fsbo-core' ), array( __( 'Yes', 'dos-fsbo-core' ), __( 'A visit is set', 'dos-fsbo-core' ), __( 'No, and no visit is planned', 'dos-fsbo-core' ) ) ),
				6 => array( __( 'Do they do what they say they will?', 'dos-fsbo-core' ), array( __( 'Yes, on time', 'dos-fsbo-core' ), __( 'Mostly', 'dos-fsbo-core' ), __( 'They have missed calls or visits', 'dos-fsbo-core' ) ) ),
				7 => array( __( 'Has everyone who decides seen the home?', 'dos-fsbo-core' ), array( __( 'Yes', 'dos-fsbo-core' ), __( 'Someone still needs to', 'dos-fsbo-core' ), __( 'I do not know who decides', 'dos-fsbo-core' ) ) ),
				8 => array( __( 'Will they put an offer in writing?', 'dos-fsbo-core' ), array( __( 'Yes, or they already have', 'dos-fsbo-core' ), __( 'They say so', 'dos-fsbo-core' ), __( 'They avoid it', 'dos-fsbo-core' ) ) ),
			),
			'items'     => array(
				1 => array( __( 'Money', 'dos-fsbo-core' ), __( 'Ask: "Could you send a preapproval letter or proof of funds before we go further?" Ask every buyer the same thing.', 'dos-fsbo-core' ) ),
				2 => array( __( 'Checking the letter', 'dos-fsbo-core' ), __( 'Call the lender on a number you look up yourself, not the one on the letter, and confirm that it is real and current.', 'dos-fsbo-core' ) ),
				3 => array( __( 'Timing', 'dos-fsbo-core' ), __( 'Ask: "When would you like to be in your next home?" Then ask what could change that date.', 'dos-fsbo-core' ) ),
				4 => array( __( 'Their current home', 'dos-fsbo-core' ), __( 'Ask whether it is listed, in escrow or sold. A sale that depends on another sale has more ways to slip.', 'dos-fsbo-core' ) ),
				5 => array( __( 'A visit', 'dos-fsbo-core' ), __( 'Offer two set times. If they cannot come, offer a live video tour before you talk price.', 'dos-fsbo-core' ) ),
				6 => array( __( 'Follow-through', 'dos-fsbo-core' ), __( 'Give one small next step with a date, such as sending a letter by Friday. See whether it happens.', 'dos-fsbo-core' ) ),
				7 => array( __( 'Who decides', 'dos-fsbo-core' ), __( 'Ask: "Is there anyone else who needs to see it before you decide?" Then set one visit for all of them.', 'dos-fsbo-core' ) ),
				8 => array( __( 'A written offer', 'dos-fsbo-core' ), __( 'Say: "I am glad to look at any offer in writing." Do not negotiate far on a spoken number.', 'dos-fsbo-core' ) ),
			),
			'boxes'     => array(
				__( 'Has any of this happened? Check all that fit.', 'dos-fsbo-core' ),
				array(
					array( 'flag', __( 'They offered to overpay and have me send some back', 'dos-fsbo-core' ), __( 'Overpayment', 'dos-fsbo-core' ), __( 'Do not send anything back. A check can look cleared and still be returned weeks later.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'They asked for a login, a code or my ID or bank details', 'dos-fsbo-core' ), __( 'Personal details', 'dos-fsbo-core' ), __( 'Share none of these. A buyer does not need them to see your home or make an offer.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'They want to skip escrow or handle the deposit privately', 'dos-fsbo-core' ), __( 'Escrow', 'dos-fsbo-core' ), __( 'Keep the deposit and the closing with a licensed escrow or title company that you have checked yourself.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'They refuse to call, meet or do a live video', 'dos-fsbo-core' ), __( 'Contact', 'dos-fsbo-core' ), __( 'Do not go further until you have spoken live and checked who they are.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'I got new or changed payment instructions', 'dos-fsbo-core' ), __( 'Payment instructions', 'dos-fsbo-core' ), __( 'Do not send money. Call the escrow company on a number you already trust and confirm by voice.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'They want to move in or have keys before closing', 'dos-fsbo-core' ), __( 'Early move-in', 'dos-fsbo-core' ), __( 'Say no until an attorney has reviewed it. Someone living in the home before closing can be hard to remove if the sale fails.', 'dos-fsbo-core' ) ),
					self::none(),
				),
			),
			'list'      => __( 'What to ask or do next', 'dos-fsbo-core' ),
			'email'     => __( 'Want this list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'This Buyer Looks Serious', 'dos-fsbo-core' ), __( 'They have shown the money, the timing and the follow-through you want to see. Keep things moving and ask for the offer in writing.', 'dos-fsbo-core' ), array( 'quiz_offer', 'resources' ) ),
				'b' => array( __( 'Promising, With Gaps', 'dos-fsbo-core' ), __( 'There is real interest here, but you do not know enough yet. Ask the questions below before you hold the home or turn others away.', 'dos-fsbo-core' ), array( 'resources' ), 'quiz_offer' ),
				'c' => array( __( 'Not Ready Yet', 'dos-fsbo-core' ), __( 'Stay polite and keep showing the home to others. If this buyer comes back with answers to the points below, you can pick it up again.', 'dos-fsbo-core' ), array( 'resources' ) ),
				'd' => array( __( 'Stop and Verify First', 'dos-fsbo-core' ), __( 'Something you checked is a common warning sign of a scam. It may have an honest explanation, but do not send money, share details or sign anything until you have confirmed it on your own. If you already sent money, call your bank right away.', 'dos-fsbo-core' ), array( 'resources' ) ),
			),
			'small'     => __( 'This quiz is general information. It is not legal or real estate advice, and it cannot tell you whether a buyer is honest or will close.', 'dos-fsbo-core' ),
		);
	}

	private static function offer() {
		return array(
			'title'     => __( 'How Strong Is This Offer?', 'dos-fsbo-core' ),
			'slug'      => 'how-strong-is-this-offer',
			'part'      => 'offer',
			'blurb'     => __( 'Look past the price at the money, the conditions and the dates.', 'dos-fsbo-core' ),
			'review'    => true,
			'intro'     => __( 'The highest price is not always the best offer. Have the offer in front of you and answer 11 quick questions about the money, the conditions and the dates. You get a list of what to ask or counter.', 'dos-fsbo-core' ),
			'mode'      => 'score',
			'a'         => 15,
			'b'         => 8,
			'questions' => array(
				1  => array( __( 'What would this offer leave you after all costs?', 'dos-fsbo-core' ), array( __( 'Close to what I want', 'dos-fsbo-core' ), __( 'Less, but close enough to counter', 'dos-fsbo-core' ), __( 'Far less, or I have not worked it out', 'dos-fsbo-core' ) ) ),
				2  => array( __( 'Is the offer in writing and complete?', 'dos-fsbo-core' ), array( __( 'Written, signed and filled in', 'dos-fsbo-core' ), __( 'Written, with parts missing', 'dos-fsbo-core' ), __( 'Spoken, or in a text or email', 'dos-fsbo-core' ) ) ),
				3  => array( __( 'Has the buyer proved they can pay?', 'dos-fsbo-core' ), array( __( 'Yes, preapproved or proof of funds, and I checked', 'dos-fsbo-core' ), __( 'I have a letter but have not checked it', 'dos-fsbo-core' ), __( 'No proof yet', 'dos-fsbo-core' ) ) ),
				4  => array( __( 'How big is the deposit, and where does it go?', 'dos-fsbo-core' ), array( __( 'About 3 percent or more, to escrow', 'dos-fsbo-core' ), __( 'Smaller, to escrow', 'dos-fsbo-core' ), __( 'None, or it is not clear', 'dos-fsbo-core' ) ) ),
				5  => array( __( 'How far along is the buyer\'s loan?', 'dos-fsbo-core' ), array( __( 'Paying cash, or the lender has reviewed their file', 'dos-fsbo-core' ), __( 'They have applied', 'dos-fsbo-core' ), __( 'Not started, or I do not know', 'dos-fsbo-core' ) ) ),
				6  => array( __( 'What conditions can the buyer cancel under?', 'dos-fsbo-core' ), array( __( 'Few, with short dates', 'dos-fsbo-core' ), __( 'The usual ones, each with a date', 'dos-fsbo-core' ), __( 'Many, open ended or unclear', 'dos-fsbo-core' ) ) ),
				7  => array( __( 'Does it depend on the buyer selling a home?', 'dos-fsbo-core' ), array( __( 'No', 'dos-fsbo-core' ), __( 'Yes, and that home is in escrow', 'dos-fsbo-core' ), __( 'Yes, and it has not sold', 'dos-fsbo-core' ) ) ),
				8  => array( __( 'Does the closing date work for you?', 'dos-fsbo-core' ), array( __( 'Yes', 'dos-fsbo-core' ), __( 'I could make it work', 'dos-fsbo-core' ), __( 'No, or there is no date', 'dos-fsbo-core' ) ) ),
				9  => array( __( 'Does the buyer want credits, repairs or fees paid?', 'dos-fsbo-core' ), array( __( 'None, or very little', 'dos-fsbo-core' ), __( 'Some, and I have counted them', 'dos-fsbo-core' ), __( 'A lot, or I have not added them up', 'dos-fsbo-core' ) ) ),
				10 => array( __( 'Who will review it before you sign?', 'dos-fsbo-core' ), array( __( 'My attorney or agent', 'dos-fsbo-core' ), __( 'I know I need someone', 'dos-fsbo-core' ), __( 'I planned to do it alone', 'dos-fsbo-core' ) ) ),
			),
			'items'     => array(
				1  => array( __( 'Net amount', 'dos-fsbo-core' ), __( 'Take off your loan, closing costs, credits and any fees, then compare offers on what is left. The calculator on {resources} can help.', 'dos-fsbo-core' ) ),
				2  => array( __( 'Get it in writing', 'dos-fsbo-core' ), __( 'Ask for a complete, signed offer. Do not agree to terms by text or on the phone.', 'dos-fsbo-core' ) ),
				3  => array( __( 'Proof', 'dos-fsbo-core' ), __( 'Ask for a current preapproval letter or proof of funds, and call the lender or bank on a number you look up yourself.', 'dos-fsbo-core' ) ),
				4  => array( __( 'Deposit', 'dos-fsbo-core' ), __( 'Ask for the amount, the date it is due and the escrow company that will hold it. A larger deposit usually shows more commitment.', 'dos-fsbo-core' ) ),
				5  => array( __( 'Loan', 'dos-fsbo-core' ), __( 'Ask the lender what is still needed for approval and how long it should take. Compare that with the closing date.', 'dos-fsbo-core' ) ),
				6  => array( __( 'Conditions', 'dos-fsbo-core' ), __( 'Ask for an end date on every condition, such as inspection, loan and appraisal. You can counter with shorter ones.', 'dos-fsbo-core' ) ),
				7  => array( __( 'Their sale', 'dos-fsbo-core' ), __( 'Ask for the status of the other home and a date by which it must sell. Ask your reviewer about the right to keep showing yours.', 'dos-fsbo-core' ) ),
				8  => array( __( 'Closing date', 'dos-fsbo-core' ), __( 'Counter with a date that fits your move. If you need time after closing, have a written agreement reviewed first.', 'dos-fsbo-core' ) ),
				9  => array( __( 'Credits and fees', 'dos-fsbo-core' ), __( 'Add up every credit, repair and fee the offer asks you to pay, including any for the buyer\'s agent. Take the total off the price.', 'dos-fsbo-core' ) ),
				10 => array( __( 'Review', 'dos-fsbo-core' ), __( 'Have the offer reviewed before you sign or counter. {attorney} explains how to find someone.', 'dos-fsbo-core' ) ),
			),
			'boxes'     => array(
				__( 'Is any of this true? Check all that fit.', 'dos-fsbo-core' ),
				array(
					array( 'flag', __( 'The buyer wants to skip escrow or pay the deposit privately', 'dos-fsbo-core' ), __( 'Escrow', 'dos-fsbo-core' ), __( 'Keep the deposit and the closing with a licensed escrow or title company that you have checked yourself.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'Part of the price would be paid to me later', 'dos-fsbo-core' ), __( 'Paying you later', 'dos-fsbo-core' ), __( 'This makes you the lender. Do not agree until an attorney has explained the risks and written the terms.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'I am being pushed to sign today', 'dos-fsbo-core' ), __( 'Pressure', 'dos-fsbo-core' ), __( 'Check the expiration date on the offer and use the time you have. You can ask for more.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'The buyer can hand the contract to someone else', 'dos-fsbo-core' ), __( 'Assignment', 'dos-fsbo-core' ), __( 'Look for words such as "and/or assigns". Ask who will really buy the home and whether you want to allow it.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'The buyer wants to move in before closing', 'dos-fsbo-core' ), __( 'Early move-in', 'dos-fsbo-core' ), __( 'Say no until an attorney has reviewed it. Someone living in the home before closing can be hard to remove if the sale fails.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'I have more than one offer', 'dos-fsbo-core' ), __( 'More than one offer', 'dos-fsbo-core' ), __( 'Compare them side by side on net amount, proof and dates. Get advice before you counter more than one, so that you never accept two.', 'dos-fsbo-core' ) ),
					self::none(),
				),
			),
			'list'      => __( 'What to ask or counter', 'dos-fsbo-core' ),
			'email'     => __( 'Want this list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'A Strong Offer on Paper', 'dos-fsbo-core' ), __( 'The money, the conditions and the dates look solid. Have the contract reviewed before you sign, and answer before it expires.', 'dos-fsbo-core' ), array( 'attorney' ), 'quiz_closing' ),
				'b' => array( __( 'Worth a Counter', 'dos-fsbo-core' ), __( 'There is a deal to be made here, but some terms need work. Use the list below to decide what to ask for. A counter normally replaces the offer, so change only what matters to you.', 'dos-fsbo-core' ), array( 'attorney' ), 'options' ),
				'c' => array( __( 'Weak as Written', 'dos-fsbo-core' ), __( 'Too much is missing or stacked against you. You do not have to accept it or turn it down today. Ask for the points below in writing and see what comes back.', 'dos-fsbo-core' ), array( 'attorney' ), 'options' ),
				'd' => array( __( 'Get It Reviewed Before You Answer', 'dos-fsbo-core' ), __( 'Something you checked can put your home or your money at risk. Do not sign or counter until an attorney has read the offer.', 'dos-fsbo-core' ), array( 'attorney' ) ),
			),
			'small'     => __( 'This quiz is general information. It is not legal, tax or real estate advice, and it does not replace a review of your offer.', 'dos-fsbo-core' ),
		);
	}

	/** California law. Sources: Civil Code 1102 and following, 1103, 1710.2, 4525; the DRE reference book. */
	private static function disclosures() {
		$yes_no = array( __( 'No', 'dos-fsbo-core' ), __( 'Yes', 'dos-fsbo-core' ), __( 'I am not sure', 'dos-fsbo-core' ) );
		return array(
			'title'     => __( 'Which Disclosures Might I Need?', 'dos-fsbo-core' ),
			'slug'      => 'which-disclosures-might-i-need',
			'part'      => 'list',
			'blurb'     => __( 'Build a starting list of the forms your sale may need.', 'dos-fsbo-core' ),
			'review'    => true,
			'state'     => 'CA',
			'intro'     => __( 'California sellers have to tell buyers a lot in writing, even without an agent. Answer 11 quick questions about your home and get a starting list. If you are not sure about an answer, say so and we will keep that item on the list.', 'dos-fsbo-core' ),
			'mode'      => 'list',
			'questions' => array(
				1  => array( __( 'When was the home built?', 'dos-fsbo-core' ), array( __( 'Before 1960', 'dos-fsbo-core' ), __( '1960 to 1977', 'dos-fsbo-core' ), __( '1978 to 2009', 'dos-fsbo-core' ), __( '2010 or later', 'dos-fsbo-core' ), __( 'I am not sure', 'dos-fsbo-core' ) ) ),
				2  => array( __( 'Is there a homeowners association?', 'dos-fsbo-core' ), $yes_no ),
				3  => array( __( 'Who is selling the home?', 'dos-fsbo-core' ), array( __( 'The owner, and every owner agrees', 'dos-fsbo-core' ), __( 'An executor, administrator or trustee', 'dos-fsbo-core' ), __( 'An owner, but not every owner has agreed', 'dos-fsbo-core' ), __( 'An owner, to a spouse, child or co-owner', 'dos-fsbo-core' ) ) ),
				4  => array( __( 'Have you owned it for less than 18 months?', 'dos-fsbo-core' ), array( __( 'No', 'dos-fsbo-core' ), __( 'Yes, and a contractor did work on it', 'dos-fsbo-core' ), __( 'Yes, with no contractor work', 'dos-fsbo-core' ) ) ),
				5  => array( __( 'Was anything added, converted or remodeled without a permit?', 'dos-fsbo-core' ), $yes_no ),
				6  => array( __( 'Do you know of any problems, past or present?', 'dos-fsbo-core' ), array( __( 'No', 'dos-fsbo-core' ), __( 'Yes, such as leaks, cracks, pests, noise or a boundary dispute', 'dos-fsbo-core' ), __( 'I am not sure', 'dos-fsbo-core' ) ) ),
				7  => array( __( 'Does a tenant live there?', 'dos-fsbo-core' ), array( __( 'No', 'dos-fsbo-core' ), __( 'Yes', 'dos-fsbo-core' ) ) ),
				8  => array( __( 'Is it in a high or very high fire hazard zone?', 'dos-fsbo-core' ), $yes_no ),
				9  => array( __( 'Does the property tax bill show special taxes, bonds or a PACE loan?', 'dos-fsbo-core' ), $yes_no ),
				10 => array( __( 'Is any equipment leased or financed, such as solar panels?', 'dos-fsbo-core' ), $yes_no ),
				11 => array( __( 'Has anyone died in the home in the past three years?', 'dos-fsbo-core' ), $yes_no ),
			),
			'items'     => array(
				'exempt'  => array( __( 'Who is selling', 'dos-fsbo-core' ), __( 'Some sales by executors, trustees, spouses and co-owners do not need every form below. Ask an attorney which ones apply. You should still tell the buyer about serious problems you know of.', 'dos-fsbo-core' ) ),
				'tenant'  => array( __( 'Tenant', 'dos-fsbo-core' ), __( 'Gather the lease, the deposit amount and the payment record. State and local rules can limit how and when a tenancy ends, so talk to an attorney before you promise a buyer an empty home.', 'dos-fsbo-core' ) ),
				'tds'     => array( __( 'Transfer Disclosure Statement', 'dos-fsbo-core' ), __( 'The main form. You describe the home, what works and the problems you know of. If a buyer gets it after the offer is signed, they usually have a few days to cancel, so do it early.', 'dos-fsbo-core' ) ),
				'nhd'     => array( __( 'Natural Hazard Disclosure', 'dos-fsbo-core' ), __( 'Says whether the home is in a mapped flood, fire or earthquake zone. Many sellers order a report from a hazard disclosure company.', 'dos-fsbo-core' ) ),
				'safety'  => array( __( 'Water heater and alarms', 'dos-fsbo-core' ), __( 'You confirm in writing that the water heater is braced and that smoke alarms meet the rules. Check carbon monoxide alarms at the same time.', 'dos-fsbo-core' ) ),
				'lead'    => array( __( 'Lead-based paint', 'dos-fsbo-core' ), __( 'For homes built before 1978. You give the buyer the federal lead pamphlet, a signed disclosure and any reports you have. The buyer can have up to 10 days to test unless you both agree otherwise.', 'dos-fsbo-core' ) ),
				'quake'   => array( __( 'Earthquake safety guide', 'dos-fsbo-core' ), __( 'For homes built before 1960. You give the buyer the state\'s Homeowner\'s Guide to Earthquake Safety and report known weaknesses, such as a house that is not bolted to its foundation.', 'dos-fsbo-core' ) ),
				'space'   => array( __( 'Defensible space', 'dos-fsbo-core' ), __( 'In a high or very high fire hazard zone, you may need proof that the brush around the home meets the rules, or a written agreement with the buyer about it. Ask your local fire department.', 'dos-fsbo-core' ) ),
				'harden'  => array( __( 'Fire hardening notice', 'dos-fsbo-core' ), __( 'For homes built before 2010 in those same zones. It lists features that can let embers in, such as open vents, and the fire safety upgrades you have made.', 'dos-fsbo-core' ) ),
				'hoa'     => array( __( 'HOA documents', 'dos-fsbo-core' ), __( 'Order the governing documents, budget, insurance summary and a statement of what you owe from your association. They can take days or weeks to arrive and there may be a fee.', 'dos-fsbo-core' ) ),
				'flip'    => array( __( 'Recent contractor work', 'dos-fsbo-core' ), __( 'If you accept an offer within 18 months of taking title, you list the work your contractors did, name those over a set dollar amount and hand over the permits you have.', 'dos-fsbo-core' ) ),
				'permits' => array( __( 'Work without permits', 'dos-fsbo-core' ), __( 'Say what was done and that you have no permit, or that you do not know. Your city or county building department can show you what is on file.', 'dos-fsbo-core' ) ),
				'known'   => array( __( 'Known problems', 'dos-fsbo-core' ), __( 'Write down each problem, when it happened and what was done, and keep the receipts. When in doubt, disclose it. If you are not sure, say that you do not know. Do not guess.', 'dos-fsbo-core' ) ),
				'tax'     => array( __( 'Special taxes and assessments', 'dos-fsbo-core' ), __( 'Ask your tax collector or the district for the notice buyers must receive for a Mello-Roos or similar district. If there is a PACE loan, ask your escrow officer how it would be handled.', 'dos-fsbo-core' ) ),
				'lease'   => array( __( 'Leased or financed equipment', 'dos-fsbo-core' ), __( 'Get a copy of the agreement and ask the company what it takes to transfer it or pay it off.', 'dos-fsbo-core' ) ),
				'death'   => array( __( 'A death in the home', 'dos-fsbo-core' ), __( 'A death within the past three years may need to be disclosed. If a buyer asks you directly, answer truthfully no matter how long ago it was.', 'dos-fsbo-core' ) ),
				'local'   => array( __( 'Local reports', 'dos-fsbo-core' ), __( 'Some cities require their own report or inspection before a sale. Ask your city\'s building department.', 'dos-fsbo-core' ) ),
				'forms'   => array( __( 'Tax withholding forms', 'dos-fsbo-core' ), __( 'Escrow will ask you for a federal form about foreign status and California Form 593. Answer them early so that nothing is held back by mistake.', 'dos-fsbo-core' ) ),
			),
			'when'      => array(
				'exempt'  => array( array( 3, array( 1, 3 ) ) ),
				'tenant'  => array( array( 7, array( 1 ) ) ),
				'tds'     => array(),
				'nhd'     => array(),
				'safety'  => array(),
				'lead'    => array( array( 1, array( 0, 1, 4 ) ) ),
				'quake'   => array( array( 1, array( 0, 4 ) ) ),
				'space'   => array( array( 8, array( 1, 2 ) ) ),
				'harden'  => array( array( 8, array( 1, 2 ) ), array( 1, array( 0, 1, 2, 4 ) ) ),
				'hoa'     => array( array( 2, array( 1, 2 ) ) ),
				'flip'    => array( array( 4, array( 1 ) ) ),
				'permits' => array( array( 5, array( 1, 2 ) ) ),
				'known'   => array( array( 6, array( 1, 2 ) ) ),
				'tax'     => array( array( 9, array( 1, 2 ) ) ),
				'lease'   => array( array( 10, array( 1, 2 ) ) ),
				'death'   => array( array( 11, array( 1, 2 ) ) ),
				'local'   => array(),
				'forms'   => array(),
			),
			// Any one of these answers gives result d.
			'flags'     => array( array( 3, array( 1, 2 ) ), array( 7, array( 1 ) ) ),
			'list'      => __( 'Your starting list', 'dos-fsbo-core' ),
			'email'     => __( 'Want this list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'Here Is Your Starting List', 'dos-fsbo-core' ), __( 'Based on your answers, these are the disclosures to look into first. Your sale may need others. Start them before you list, and have an attorney or agent check the finished set.', 'dos-fsbo-core' ), array( 'attorney' ), 'paperwork' ),
				'd' => array( __( 'Start With an Attorney, Then This List', 'dos-fsbo-core' ), __( 'Who is selling, or who lives there, can change which forms you need and when you can sell. Talk to an attorney first and bring this list with you.', 'dos-fsbo-core' ), array( 'attorney' ), 'paperwork' ),
			),
			'small'     => __( 'This is general information for one to four unit homes in California, not legal advice. It is not a complete list. Laws change, and local rules may add to it.', 'dos-fsbo-core' ),
		);
	}

	/** The usual dates in California's common purchase agreement; the signed contract always wins. */
	private static function closing() {
		$task = array( __( 'Done', 'dos-fsbo-core' ), __( 'Not yet', 'dos-fsbo-core' ), __( 'Does not apply', 'dos-fsbo-core' ) );
		return array(
			'title'     => __( 'Am I on Track to Close?', 'dos-fsbo-core' ),
			'slug'      => 'am-i-on-track-to-close',
			'part'      => 'close',
			'blurb'     => __( 'See what is done, what is late and what comes next in escrow.', 'dos-fsbo-core' ),
			'review'    => true,
			'state'     => 'CA',
			'intro'     => __( 'For sellers who have accepted an offer. Answer 13 quick questions to see what is done, what to do now and what is coming up. The timing follows common California contract dates. Your signed contract may set different ones, and it always comes first.', 'dos-fsbo-core' ),
			'mode'      => 'stage',
			'questions' => array(
				1  => array( __( 'Where are you in the sale?', 'dos-fsbo-core' ), array( __( 'The first week after I accepted', 'dos-fsbo-core' ), __( 'Past the first week, conditions still open', 'dos-fsbo-core' ), __( 'Past the conditions, more than a week to closing', 'dos-fsbo-core' ), __( 'Closing is within a week', 'dos-fsbo-core' ) ) ),
				2  => array( __( 'Is escrow open, with the signed contract?', 'dos-fsbo-core' ), $task ),
				3  => array( __( 'Has escrow confirmed the buyer\'s deposit?', 'dos-fsbo-core' ), $task ),
				4  => array( __( 'Have you given the buyer your disclosures?', 'dos-fsbo-core' ), $task ),
				5  => array( __( 'Have you ordered the HOA documents?', 'dos-fsbo-core' ), $task ),
				6  => array( __( 'Have you read the preliminary title report?', 'dos-fsbo-core' ), $task ),
				7  => array( __( 'Does escrow have your loan and lien details?', 'dos-fsbo-core' ), $task ),
				8  => array( __( 'Are the inspections and any repair requests settled in writing?', 'dos-fsbo-core' ), $task ),
				9  => array( __( 'Is the appraisal done?', 'dos-fsbo-core' ), $task ),
				10 => array( __( 'Has the buyer removed their conditions in writing?', 'dos-fsbo-core' ), $task ),
				11 => array( __( 'Are the repairs you agreed to finished?', 'dos-fsbo-core' ), $task ),
				12 => array( __( 'Have you checked your closing statement?', 'dos-fsbo-core' ), $task ),
			),
			// Question number => heading, text, and the stage (0 to 3, question 1's answers) by whose end it is usually done.
			'items'     => array(
				2  => array( __( 'Open escrow', 'dos-fsbo-core' ), __( 'Send the signed contract to the escrow company named in it, and get your officer\'s name and phone number.', 'dos-fsbo-core' ), 0 ),
				3  => array( __( 'Deposit', 'dos-fsbo-core' ), __( 'Ask escrow whether the deposit has arrived. It is commonly due within three business days of acceptance.', 'dos-fsbo-core' ), 0 ),
				4  => array( __( 'Disclosures', 'dos-fsbo-core' ), __( 'Get every disclosure to the buyer and keep signed copies. Seven days after acceptance is common. A late form can give the buyer a new chance to cancel.', 'dos-fsbo-core' ), 0 ),
				5  => array( __( 'HOA documents', 'dos-fsbo-core' ), __( 'Order them now. Associations can take days or weeks, and the buyer needs time to read them.', 'dos-fsbo-core' ), 0 ),
				6  => array( __( 'Title report', 'dos-fsbo-core' ), __( 'Read it for liens, old loans or names you do not recognize, and ask your title officer about anything that surprises you.', 'dos-fsbo-core' ), 1 ),
				7  => array( __( 'Loan payoff', 'dos-fsbo-core' ), __( 'Give escrow the details of every loan or lien so that they can order payoff amounts.', 'dos-fsbo-core' ), 1 ),
				8  => array( __( 'Inspections and repairs', 'dos-fsbo-core' ), __( 'Answer repair requests in writing, with amounts and dates. A spoken promise is hard to prove.', 'dos-fsbo-core' ), 1 ),
				9  => array( __( 'Appraisal', 'dos-fsbo-core' ), __( 'Ask the buyer whether it is scheduled and make the home easy to visit.', 'dos-fsbo-core' ), 1 ),
				10 => array( __( 'Conditions', 'dos-fsbo-core' ), __( 'Ask for written removal of each condition by its date. Seventeen days after acceptance is common. If a date passes, talk to your reviewer about a written notice.', 'dos-fsbo-core' ), 1 ),
				11 => array( __( 'Agreed repairs', 'dos-fsbo-core' ), __( 'Finish them before the buyer\'s final walkthrough, which is often in the last five days. Keep receipts and photos.', 'dos-fsbo-core' ), 2 ),
				12 => array( __( 'Closing statement', 'dos-fsbo-core' ), __( 'Ask escrow for an estimate and check the price, credits, payoff and fees line by line. Give your own payment details to escrow in person or by a phone number you trust, never by reply to an email.', 'dos-fsbo-core' ), 3 ),
			),
			'boxes'     => array(
				__( 'Has any of this happened? Check all that fit.', 'dos-fsbo-core' ),
				array(
					array( 'flag', __( 'The buyer missed a date in the contract', 'dos-fsbo-core' ), __( 'Missed date', 'dos-fsbo-core' ), __( 'Do not cancel or keep the deposit on your own. Your contract may require a written notice first.', 'dos-fsbo-core' ) ),
					array( 'flag', __( 'The buyer wants to cancel or change the price', 'dos-fsbo-core' ), __( 'Changes', 'dos-fsbo-core' ), __( 'Do not agree by phone or text. Have your reviewer check what the contract allows, then answer in writing.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'I got payment instructions by email', 'dos-fsbo-core' ), __( 'Payment instructions', 'dos-fsbo-core' ), __( 'Call escrow on a number you already trust and confirm by voice before anyone sends money.', 'dos-fsbo-core' ) ),
					array( 'note', __( 'The buyer wants to move in before closing', 'dos-fsbo-core' ), __( 'Early move-in', 'dos-fsbo-core' ), __( 'Say no until an attorney has reviewed it. Someone living in the home before closing can be hard to remove if the sale fails.', 'dos-fsbo-core' ) ),
					self::none(),
				),
			),
			'groups'    => array(
				'over'  => __( 'Usually done by now', 'dos-fsbo-core' ),
				'now'   => __( 'Do these now', 'dos-fsbo-core' ),
				'later' => __( 'Coming up', 'dos-fsbo-core' ),
			),
			'list'      => __( 'Also for you', 'dos-fsbo-core' ),
			'email'     => __( 'Want this list by email?', 'dos-fsbo-core' ),
			'results'   => array(
				'a' => array( __( 'You Are on Track', 'dos-fsbo-core' ), __( 'Nothing looks late for this point in the sale. Keep up with anything listed below and check in with escrow once a week.', 'dos-fsbo-core' ), array( 'paperwork' ) ),
				'b' => array( __( 'A Few Things Need Attention', 'dos-fsbo-core' ), __( 'Something that is usually done by now is still open. Check the date in your contract, then call escrow or the buyer today.', 'dos-fsbo-core' ), array( 'email' ), 'paperwork' ),
				'c' => array( __( 'You Are Behind', 'dos-fsbo-core' ), __( 'Several things that are usually done by now are still open. Compare them with the dates in your contract and call escrow today. If you cannot catch up, get help before a date passes.', 'dos-fsbo-core' ), array( 'attorney' ), 'options' ),
				'd' => array( __( 'Get Advice Before You Respond', 'dos-fsbo-core' ), __( 'What you do next can affect the deposit and your right to cancel. Talk to an attorney or your agent before you reply to the buyer. Your list is below.', 'dos-fsbo-core' ), array( 'attorney' ) ),
			),
			'small'     => __( 'This quiz is general information, not legal advice. Your signed contract and your escrow instructions control what is due and when.', 'dos-fsbo-core' ),
		);
	}
}
