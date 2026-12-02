import { ChevronLeft, ChevronRight } from "lucide-react";
import React, { useState } from "react";
import { CALENDAR_DAY_NAMES, CALENDAR_MONTH_NAMES } from "../constants/config";
import { THEMES } from "../constants/theme";
import type { CalendarWidgetProps } from "../types";

export const CalendarWidget = ({
	lang,
	checkIn,
	checkOut,
	onSelectDate,
	propertyId = "1707",
}: CalendarWidgetProps) => {
	const [viewDate, setViewDate] = useState(new Date());
	const theme = THEMES[propertyId];

	const daysInMonth = new Date(
		viewDate.getFullYear(),
		viewDate.getMonth() + 1,
		0,
	).getDate();
	const firstDayOfMonth = new Date(
		viewDate.getFullYear(),
		viewDate.getMonth(),
		1,
	).getDay();

	const nextMonth = () => {
		setViewDate(new Date(viewDate.getFullYear(), viewDate.getMonth() + 1, 1));
	};

	const prevMonth = () => {
		setViewDate(new Date(viewDate.getFullYear(), viewDate.getMonth() - 1, 1));
	};

	const days = [];
	for (let i = 0; i < firstDayOfMonth; i++) {
		days.push(
			<div key={`empty-${i}`} className="w-8 h-8 md:w-10 md:h-10"></div>,
		);
	}

	const today = new Date();
	today.setHours(0, 0, 0, 0);

	for (let i = 1; i <= daysInMonth; i++) {
		const thisDate = new Date(viewDate.getFullYear(), viewDate.getMonth(), i);
		const isPast = thisDate < today;

		const isCheckIn = checkIn && thisDate.getTime() === checkIn.getTime();
		const isCheckOut = checkOut && thisDate.getTime() === checkOut.getTime();
		const isInRange =
			checkIn && checkOut && thisDate > checkIn && thisDate < checkOut;

		let bgClass = `bg-white ${theme.calendarDayHoverBg} ${theme.calendarDayText}`;
		if (isPast) {
			bgClass = "bg-transparent text-slate-300 cursor-not-allowed";
		} else if (isCheckIn || isCheckOut) {
			bgClass = theme.calendarDaySelected;
		} else if (isInRange) {
			bgClass = theme.calendarDayInRange;
		}

		days.push(
			<button
				key={`day-${i}`}
				disabled={isPast}
				type="button"
				onClick={() => onSelectDate?.(thisDate)}
				className={`calendar-day w-8 h-8 md:w-10 md:h-10 rounded-full flex items-center justify-center text-sm transition-all font-medium ${bgClass}`}
			>
				{i}
			</button>,
		);
	}

	return (
		<div className="w-full max-w-sm mx-auto select-none" id="calendar-widget">
			<div className="flex items-center justify-between mb-4">
				<button
					id="btn-prev-month"
					type="button"
					onClick={prevMonth}
					className={`p-2 ${theme.calendarDayHoverBg} rounded-full transition-colors`}
				>
					<ChevronLeft className={`w-5 h-5 ${theme.textColor}`} />
				</button>
				<div
					id="month-label"
					className={`font-bold text-lg ${theme.textColor}`}
				>
					{CALENDAR_MONTH_NAMES[lang][viewDate.getMonth()]}{" "}
					{viewDate.getFullYear()}
				</div>
				<button
					id="btn-next-month"
					type="button"
					onClick={nextMonth}
					className={`p-2 ${theme.calendarDayHoverBg} rounded-full transition-colors`}
				>
					<ChevronRight className={`w-5 h-5 ${theme.textColor}`} />
				</button>
			</div>
			<div className="grid grid-cols-7 gap-1 mb-2">
				{CALENDAR_DAY_NAMES[lang].map((day) => (
					<div
						key={day}
						className={`text-center text-xs font-bold ${theme.calendarDayNamesHeader} py-2`}
					>
						{day}
					</div>
				))}
			</div>
			<div
				id="calendar-grid"
				className="grid grid-cols-7 gap-1 justify-items-center"
			>
				{days}
			</div>
		</div>
	);
};
